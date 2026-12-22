<?php

namespace App\Services;

use App\Models\ArsipLog;
use App\Models\Listing;
use App\Models\ListingStage;
use App\Models\MasterConveyor;
use App\Services\Listing\ListingFetchResult;
use App\Services\Listing\ListingSourceInterface;
use App\Services\Listing\SirepListingAdapter;
use App\Services\Listing\SyncActivity;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sinkronisasi listing dari SIREP ke listing_stage.
 *
 * ── Perbedaan dengan jai_ekanban ─────────────────────────────────────────────
 *
 * jai_ekanban membaca database SIREP lama dan bekerja dengan pola "tambah saja":
 * baris yang kombinasinya sudah ada di staging dilewati, bukan diperbarui. Pola itu
 * tidak dapat mendeteksi revisi maupun pembatalan.
 *
 * jai_ekanban2 membaca REST API SIREP. Karena API belum menyediakan `updated_at`
 * maupun penanda pembatalan, sinkronisasi di sini bekerja sebagai REKONSILIASI:
 * isi staging dicerminkan terhadap respons API untuk rentang yang diminta.
 *
 *   - kunci ada di API, isi sama    -> dibiarkan
 *   - kunci ada di API, isi berbeda -> DIPERBARUI di baris yang sama (menangkap revisi)
 *   - kunci tidak ada di API        -> DIHAPUS      (menangkap pembatalan)
 *   - kunci baru                    -> DITAMBAHKAN
 *
 * Kuncinya id SIREP pada tanggal × conveyor (SirepListingAdapter::keyOf), sehingga
 * perubahan seq, qty, maupun assy code memperbarui baris yang sama — id baris staging
 * yang dirujuk jadwal tetap, dan tidak ada listing dobel walaupun jadwalnya sudah
 * terkunci.
 *
 * Rekonsiliasi dihitung lebih dulu sebagai rencana (reconcile), baru kemudian ditulis.
 * Rencana yang sama dipakai pemeriksaan kesegaran layar verifikasi (compare) untuk
 * mengetahui apakah staging masih sama dengan SIREP tanpa menulis apa pun.
 *
 * ── Pengaman ────────────────────────────────────────────────────────────────
 *
 * Penghapusan hanya dilakukan untuk conveyor yang datanya berhasil diambil
 * SELURUHNYA. Conveyor yang panggilannya gagal dilewati sepenuhnya, agar gangguan
 * jaringan tidak terbaca sebagai "semua listing dibatalkan". Ditambah dua lapis
 * pengaman lain: respons kosong dan penyusutan jumlah baris yang tidak wajar
 * (lihat config/sirep.php bagian `reconcile`).
 *
 * Baris yang jadwalnya sudah terkunci atau sudah menjadi kanban tercetak tidak
 * pernah dihapus maupun dipindah; kondisi itu dilaporkan sebagai peringatan agar
 * operator tahu PPC mengubah sesuatu yang sudah telanjur diproses.
 *
 * Listing manual (source = 'manual', diinput lewat menu Listing Manual) berada di
 * luar rekonsiliasi: tidak pernah dicocokkan, diperbarui, maupun dihapus oleh
 * sinkronisasi — SIREP memang tidak mengenalnya.
 */
class ListingSyncService
{
    /** Field yang menentukan isi jadwal; perubahan di sini pada baris terkunci dilaporkan. */
    private const SCHEDULE_FIELDS = ['seq', 'assycode', 'assy', 'qty'];

    /** @var array<string, string>|null  conveyor per CO => tanggal listing pertama yang dihitung */
    private ?array $sejakPerCo = null;

    public function __construct(
        private readonly ListingSourceInterface $source,
        private readonly SirepListingAdapter $adapter,
        private readonly SyncActivity $activity,
    ) {
    }

    /**
     * Sinkronkan listing untuk satu rentang tanggal.
     *
     * Sinkron seluruh conveyor dicatat untuk badge "Sinkron" di header — berhasil maupun
     * gagal — karena listing yang tidak berubah tidak menggeser synced_at (lihat SyncActivity).
     *
     * @param  string  $startDate  Format Y-m-d
     * @param  string  $endDate    Format Y-m-d
     * @param  array<int, string>  $conveyorCodes  Kosong = seluruh conveyor aktif
     * @return array<string, mixed>
     */
    public function syncListingData($startDate, $endDate, array $conveyorCodes = [])
    {
        $result = $this->runSync($startDate, $endDate, $conveyorCodes);

        if ($conveyorCodes === []) {
            $this->activity->recordSync($result, $startDate, $endDate);
        }

        return $result;
    }

    /**
     * @param  array<int, string>  $conveyorCodes
     * @return array<string, mixed>
     */
    private function runSync($startDate, $endDate, array $conveyorCodes): array
    {
        $from = Carbon::parse($startDate)->startOfDay();
        $to   = Carbon::parse($endDate)->endOfDay();

        // Uji ketersediaan sumber lebih dulu — lebih baik berhenti dengan pesan jelas
        // daripada menghasilkan staging yang terisi separuh.
        $ping = $this->source->ping();

        if (!$ping['ok']) {
            Log::error('Listing source unreachable', ['source' => $this->source->name(), 'message' => $ping['message']]);

            return [
                'success' => false,
                'source'  => $this->source->name(),
                'message' => $ping['message'],
                'errors'  => [$ping['message']],
            ];
        }

        try {
            $fetched = $this->source->fetch($from->format('Y-m-d'), $to->format('Y-m-d'), $conveyorCodes);
        } catch (\Throwable $e) {
            Log::error('Listing fetch failed', ['source' => $this->source->name(), 'error' => $e->getMessage()]);

            return [
                'success' => false,
                'source'  => $this->source->name(),
                'message' => 'Gagal mengambil data listing: ' . $e->getMessage(),
                'errors'  => [$e->getMessage()],
            ];
        }

        return $this->applyFetched($fetched, $from, $to);
    }

    /**
     * Rencana rekonsiliasi untuk hasil pengambilan, TANPA menulis apa pun.
     *
     * @return array<string, mixed>  Lihat reconcile()
     */
    public function compare(ListingFetchResult $fetched, Carbon $from, Carbon $to): array
    {
        // Saringan arsip yang sama dengan applyFetched(): tanpa ini pemeriksaan kesegaran
        // melihat "perubahan" pada listing yang memang sengaja dilewati, lalu menyinkron ulang
        // setiap kali layar verifikasi dibuka.
        [$incoming, $from] = $this->saringArsip($this->keyIncoming($fetched), $from->copy()->startOfDay());

        return $this->reconcile(
            $incoming,
            $from,
            $to->copy()->endOfDay(),
            $fetched->scopeConveyors
        );
    }

    /**
     * Saring hasil SIREP terhadap arsip 1 bulan (ArsipService).
     *
     * - Listing sebelum batas arsip sudah dipindahkan ke file arsip (dan sisa saldonya ke
     *   saldo pindahan). Menariknya lagi membuatnya masuk tanpa catatan keluar, sehingga saldo
     *   generate per CO menjadi ganda; menghapusnya merusak listing lama yang sengaja ditahan
     *   karena masih dipakai jadwal sesudah batas. Rentang itu tidak disentuh sama sekali.
     * - Listing SIREP yang sudah diarsip (penanda listing_arsip: sudah diproduksi, atau sisanya
     *   dibawa ke saldo pindahan) lalu dipindah PPC ke tanggal sesudah batas ditolak, sama seperti
     *   listing terlindung yang dipindah (planMoves). Hanya bila TIDAK ada baris aktif dengan id
     *   SIREP yang sama: kalau ada, planMoves yang memutuskan seperti biasa.
     *
     * @param  array<string, array<string, mixed>>  $incoming
     * @return array{0: array<string, array<string, mixed>>, 1: Carbon, 2: int}  [incoming, from, jumlah ditolak]
     */
    private function saringArsip(array $incoming, Carbon $from): array
    {
        $batas = ArsipLog::batasBerlaku();
        if (!$batas) {
            return [$incoming, $from, 0];
        }

        $mulai = Carbon::parse($batas)->startOfDay();
        if ($from->lt($mulai)) {
            $from = $mulai;
        }
        $incoming = array_filter(
            $incoming,
            fn ($a) => substr((string) ($a['listing_date_time'] ?? ''), 0, 10) >= $batas
        );

        $perSumber = [];
        foreach ($incoming as $a) {
            if ((int) ($a['id_listing'] ?? 0) > 0) {
                $perSumber[$this->adapter->sourceOf($a)][] = (int) $a['id_listing'];
            }
        }
        $tolak = [];
        foreach ($perSumber as $sumber => $ids) {
            foreach (array_chunk(array_values(array_unique($ids)), 1000) as $potong) {
                $tertanda = DB::table('listing_arsip')->where('source', $sumber)->whereIn('id_listing', $potong)
                    ->pluck('id_listing')->map(fn ($v) => (int) $v)->all();
                if ($tertanda === []) {
                    continue;
                }
                $aktif = array_flip(ListingStage::where('source', $sumber)->whereIn('id_listing', $tertanda)
                    ->pluck('id_listing')->map(fn ($v) => (int) $v)->all());
                foreach ($tertanda as $id) {
                    if (!isset($aktif[$id])) {
                        $tolak[$sumber . '|' . $id] = true;
                    }
                }
            }
        }

        if ($tolak === []) {
            return [$incoming, $from, 0];
        }

        $sebelum  = count($incoming);
        $incoming = array_filter(
            $incoming,
            fn ($a) => !isset($tolak[$this->adapter->sourceOf($a) . '|' . (int) ($a['id_listing'] ?? 0)])
        );

        return [$incoming, $from, $sebelum - count($incoming)];
    }

    /**
     * Tulis hasil pengambilan ke staging.
     *
     * Dipisah dari syncListingData supaya pemeriksaan kesegaran yang sudah mengambil
     * data SIREP tidak perlu mengambilnya untuk kedua kalinya.
     *
     * @return array<string, mixed>
     */
    public function applyFetched(ListingFetchResult $fetched, Carbon $from, Carbon $to): array
    {
        $from     = $from->copy()->startOfDay();
        $to       = $to->copy()->endOfDay();
        $errors   = $fetched->errors;
        $plan     = null;

        [$incoming, $from, $diarsip] = $this->saringArsip($this->keyIncoming($fetched), $from);

        try {
            DB::transaction(function () use ($incoming, $from, $to, $fetched, &$plan) {
                // Dua sinkronisasi yang berjalan bersamaan untuk conveyor yang sama (mis.
                // generate otomatis dan pemeriksaan layar verifikasi) sama-sama melihat
                // baris yang belum ada lalu sama-sama menambahkannya. Kunci baris conveyor
                // lebih dulu — urut id seperti generate dan verify — dan baca staging
                // sesudahnya, supaya yang datang belakangan melihat hasil yang pertama.
                $this->lockConveyors($incoming, $fetched->scopeConveyors);

                $plan = $this->reconcile($incoming, $from, $to, $fetched->scopeConveyors);

                foreach ($plan['delete'] as $stage) {
                    $stage->delete();
                }

                // uq_listing_stage memuat assy code + seq, sedangkan kunci sinkron id SIREP.
                // Saat PPC menukar urutan dua listing ber-assy code sama (C6 02-11-2026: DZP8),
                // baris pertama yang diperbarui menabrak seq lama baris kedua yang belum
                // diperbarui. Parkir dulu baris yang posisinya berubah di seq sementara yang
                // pasti unik (-id), baru tulis nilai akhirnya.
                foreach ($plan['update'] as $u) {
                    if (isset($u['fields']['seq']) || isset($u['fields']['assycode'])) {
                        $u['stage']->seq = -$u['stage']->id;
                        $u['stage']->save();
                    }
                }

                foreach ($plan['update'] as $u) {
                    $u['stage']->fill($u['attributes'] + ['synced_at' => now()])->save();
                }

                // Penanda lembur saja: bukan revisi isi, jadi synced_at tidak disentuh —
                // synced_at menandai kapan isi listing terakhir berubah.
                foreach ($plan['overtime'] as $o) {
                    $o['stage']->is_overtime = $o['value'];
                    $o['stage']->save();
                }

                // Baris baru ditulis massal: pada rentang yang belum pernah ditarik hampir
                // semua baris masuk lewat jalur ini, dan satu INSERT per baris berarti
                // ribuan perjalanan ke database.
                $now     = now();
                $newRows = array_map(fn ($attributes) => $attributes + [
                    'synced_at'  => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $plan['insert']);

                foreach (array_chunk($newRows, 500) as $chunk) {
                    ListingStage::insert($chunk);
                }
            });
        } catch (\Throwable $e) {
            Log::error('Listing sync failed', ['source' => $this->source->name(), 'error' => $e->getMessage()]);

            return [
                'success' => false,
                'source'  => $this->source->name(),
                'message' => 'Sinkronisasi gagal: ' . $e->getMessage(),
                'errors'  => array_merge($errors, [$e->getMessage()]),
            ];
        }

        if ($diarsip > 0) {
            $plan['warnings'][] = "{$diarsip} listing SIREP sudah diarsip (lebih dari 1 bulan lalu) lalu muncul lagi di tanggal baru; diabaikan supaya qty-nya tidak terhitung dua kali.";
        }

        $inserted = count($plan['insert']);
        $updated  = count($plan['update']) + count($plan['overtime']);
        $deleted  = count($plan['delete']);

        Log::info('Listing sync completed', [
            'source'   => $this->source->name(),
            'range'    => $from->format('Y-m-d') . '..' . $to->format('Y-m-d'),
            'inserted' => $inserted,
            'updated'  => $updated,
            'deleted'  => $deleted,
            'skipped'  => $plan['skipped'],
            'warnings' => $plan['warnings'],
        ]);

        return [
            'success'       => true,
            'source'        => $this->source->name(),
            'total_records' => count($incoming),
            'synced'        => $inserted,
            'inserted'      => $inserted,
            'updated'       => $updated,
            'deleted'       => $deleted,
            'skipped'       => $plan['skipped'],
            'conveyors'     => $fetched->scopeConveyors,
            'warnings'      => $plan['warnings'],
            'errors'        => $errors,
            'changes'       => $this->describe($plan),
            'notes'         => $this->describeOvertime($plan),
            'date_range'    => [
                'from' => $from->format('Y-m-d'),
                'to'   => $to->format('Y-m-d'),
            ],
        ];
    }

    /**
     * Apakah sebuah rencana mengubah isi staging.
     *
     * @param  array<string, mixed>  $plan  Hasil compare()/reconcile()
     */
    public function planChangesStaging(array $plan): bool
    {
        return $plan['insert'] !== [] || $plan['update'] !== [] || $plan['delete'] !== [] || $plan['overtime'] !== [];
    }

    /**
     * Uraian perubahan isi listing untuk operator, satu kalimat per baris listing.
     *
     * @param  array<string, mixed>  $plan  Hasil compare()/reconcile()
     * @return array<int, string>
     */
    public function describe(array $plan): array
    {
        $baris = [];

        foreach ($plan['update'] as $u) {
            $rincian = [];

            foreach ($u['fields'] as $field => [$lama, $baru]) {
                $rincian[] = $this->fieldLabel($field) . ' ' . $this->nilai($lama) . ' → ' . $this->nilai($baru);
            }

            $baris[] = $this->labelListing($u['stage']->assy, $u['stage']) . ': ' . implode(', ', $rincian)
                . ($u['protected'] ? ' (jadwalnya sudah terkunci — tidak ikut berubah)' : '');
        }

        foreach ($plan['insert'] as $attributes) {
            $baris[] = $this->labelListing($attributes['assy'] ?? '-', $attributes)
                . ': listing baru, qty ' . (int) ($attributes['qty'] ?? 0) . ', seq ' . (int) ($attributes['seq'] ?? 0);
        }

        foreach ($plan['delete'] as $stage) {
            $baris[] = $this->labelListing($stage->assy, $stage) . ': '
                . ($plan['moved'][$stage->id] ?? 'dibatalkan di SIREP') . ', qty ' . (int) $stage->qty;
        }

        return $baris;
    }

    /**
     * Uraian perubahan penanda lembur saja — tidak memengaruhi isi jadwal.
     *
     * @param  array<string, mixed>  $plan  Hasil compare()/reconcile()
     * @return array<int, string>
     */
    public function describeOvertime(array $plan): array
    {
        $baris = [];

        foreach ($plan['overtime'] as $o) {
            $baris[] = 'Penanda lembur SIREP ' . trim((string) $o['stage']->conveyor) . ' '
                . Carbon::parse($o['stage']->listing_date_time)->format('d/m/Y') . ': '
                . ($o['value'] ? 'tidak → ya' : 'ya → tidak');
        }

        return array_values(array_unique($baris));
    }

    /**
     * Baris masuk di-key dengan kunci identitas.
     *
     * @return array<string, array<string, mixed>>
     */
    private function keyIncoming(ListingFetchResult $fetched): array
    {
        $incoming = [];

        foreach ($fetched->rows as $attributes) {
            $incoming[$this->adapter->keyOf($attributes)] = $attributes;
        }

        return $incoming;
    }

    /**
     * Hitung rencana rekonsiliasi.
     *
     * @param  array<string, array<string, mixed>>  $incoming
     * @param  array<int, string>|null  $scopeConveyors
     * @return array{
     *     insert: array<int, array<string, mixed>>,
     *     update: array<int, array{stage: ListingStage, attributes: array, fields: array, protected: bool}>,
     *     overtime: array<int, array{stage: ListingStage, value: bool}>,
     *     delete: array<int, ListingStage>,
     *     moved: array<int, string>,
     *     warnings: array<int, string>,
     *     skipped: int
     * }
     */
    private function reconcile(array $incoming, Carbon $from, Carbon $to, ?array $scopeConveyors): array
    {
        $this->sejakPerCo = null;
        ['keyed' => $existing, 'duplicates' => $duplicates] = $this->existingInScope($from, $to, $scopeConveyors);

        $plan = [
            'insert'   => [],
            'update'   => [],
            'overtime' => [],
            'delete'   => [],
            'moved'    => [],
            'warnings' => [],
            'skipped'  => 0,
        ];

        $baru = [];

        foreach ($incoming as $key => $attributes) {
            $stage = $existing[$key] ?? null;

            if ($stage === null) {
                $baru[$key] = $attributes;
                continue;
            }

            $fields = $this->adapter->changedFields($stage, $attributes);

            if ($fields !== []) {
                $this->planUpdate($stage, $attributes, $fields, $plan);
                continue;
            }

            if ($this->adapter->overtimeChanged($stage, $attributes)) {
                $plan['overtime'][] = ['stage' => $stage, 'value' => (bool) ($attributes['is_overtime'] ?? false)];
                continue;
            }

            $plan['skipped']++;
        }

        $sudahDiputuskan = [];
        $this->planMoves($baru, $plan, $sudahDiputuskan);
        $this->planReissues($existing, $incoming, $plan, $sudahDiputuskan);

        // Salinan dobel dari masa sinkron berkunci seq. Kembarannya sudah dicocokkan di
        // atas, jadi salinan ini bukan pembatalan — buang bila belum terlindungi.
        foreach ($duplicates as $stage) {
            if (isset($sudahDiputuskan[$stage->id])) {
                continue;
            }

            $sudahDiputuskan[$stage->id] = true;

            if ($this->isProtected($stage)) {
                $plan['warnings'][] = $this->labelListing($stage->assy, $stage)
                    . ' tercatat dobel di staging dan salinannya sudah terkunci — tidak dihapus. Mohon diperiksa.';
                continue;
            }

            $plan['delete'][]             = $stage;
            $plan['moved'][$stage->id]    = 'salinan dobel dihapus';
        }

        if (config('sirep.reconcile.delete_missing', true)) {
            $missing = array_filter(
                $existing,
                fn ($stage, $key) => !isset($incoming[$key]) && !isset($sudahDiputuskan[$stage->id]),
                ARRAY_FILTER_USE_BOTH
            );

            $this->planDeletions($missing, $existing, $incoming, $plan);
        }

        $this->holdSlotConflicts($plan);
        $this->dropSlotConflicts($plan);

        return $plan;
    }

    /**
     * Rencanakan pembaruan satu baris staging. Baris yang jadwalnya sudah terkunci tetap
     * diperbarui — staging mencerminkan SIREP — tetapi operator diberi tahu bahwa jadwalnya
     * tidak ikut berubah.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, array{0: mixed, 1: mixed}>  $fields
     */
    private function planUpdate(ListingStage $stage, array $attributes, array $fields, array &$plan): void
    {
        $protected = $this->isProtected($stage);

        $plan['update'][] = [
            'stage'      => $stage,
            'attributes' => $attributes,
            'fields'     => $fields,
            'protected'  => $protected,
        ];

        if ($protected && array_intersect(array_keys($fields), self::SCHEDULE_FIELDS)) {
            $plan['warnings'][] = $this->labelListing($stage->assy, $stage)
                . ' diubah di SIREP setelah jadwalnya diverifikasi ('
                . collect($fields)->only(self::SCHEDULE_FIELDS)
                    ->map(fn ($v, $f) => $this->fieldLabel($f) . ' ' . $this->nilai($v[0]) . ' → ' . $this->nilai($v[1]))
                    ->implode(', ')
                . '). Jadwal yang sudah diverifikasi tidak ikut berubah — unverify bila kanbannya belum dicetak.';
        }
    }

    /**
     * Listing yang diterbitkan ulang PPC: id SIREP lamanya hilang dan id baru muncul di
     * posisi yang persis sama (tanggal, conveyor, assy code, seq — posisi uq_listing_stage).
     *
     * Dengan id sebagai kunci, keduanya terbaca "lama dibatalkan + baru ditambahkan". Baris
     * lama yang tidak boleh dihapus (jadwalnya terkunci, atau ditahan pengaman penyusutan)
     * membuat baris baru menabrak uq_listing_stage, dan seluruh sinkronisasi batal untuk
     * semua conveyor (C9 02-11-2026: DRK9 seq 1, id baru 10351). Baris lama diambil alih —
     * id SIREP dan isinya diperbarui di tempat — sehingga jadwal yang merujuknya tetap terikat.
     *
     * @param  array<string, ListingStage>  $existing
     * @param  array<string, array<string, mixed>>  $incoming
     * @param  array<int, bool>  $sudahDiputuskan
     */
    private function planReissues(array $existing, array $incoming, array &$plan, array &$sudahDiputuskan): void
    {
        $lepas = [];

        foreach ($existing as $key => $stage) {
            if (!isset($incoming[$key]) && !isset($sudahDiputuskan[$stage->id])) {
                $lepas[$this->slotOf($stage->getAttributes())] = $stage;
            }
        }

        if ($lepas === []) {
            return;
        }

        $sisa = [];

        foreach ($plan['insert'] as $attributes) {
            $slot  = $this->slotOf($attributes);
            $stage = $lepas[$slot] ?? null;

            if ($stage === null) {
                $sisa[] = $attributes;
                continue;
            }

            unset($lepas[$slot]);
            $sudahDiputuskan[$stage->id] = true;

            $fields = ['id_listing' => [$stage->id_listing, $attributes['id_listing'] ?? null]]
                + $this->adapter->changedFields($stage, $attributes);

            $this->planUpdate($stage, $attributes, $fields, $plan);
        }

        $plan['insert'] = $sisa;
    }

    /**
     * Pembaruan yang posisi barunya (uq_listing_stage) masih dipegang baris staging lain sesudah
     * rencana dijalankan. Contoh: DZP8 seq 1 dibatalkan di SIREP tetapi jadwalnya sudah terkunci
     * sehingga barisnya tetap ada, lalu DZP8 yang lain naik dari seq 2 ke seq 1. Menulisnya
     * menabrak index unik dan membatalkan sinkron SEMUA conveyor, berulang di setiap sinkron.
     *
     * Baris itu ditahan di seq lamanya dan isi lainnya tetap diperbarui; seq hanya menentukan
     * urutan. Bila assy code atau shift-nya juga berubah, seluruh pembaruannya ditahan.
     */
    private function holdSlotConflicts(array &$plan): void
    {
        $posisi = fn (array $u) => $this->slotOf($u['attributes'] + ['source' => $u['stage']->source]);
        $pindah = array_filter($plan['update'], fn ($u) => $posisi($u) !== $this->slotOf($u['stage']->getAttributes()));

        if ($pindah === []) {
            return;
        }

        $dihapus    = array_fill_keys(array_map(fn ($stage) => $stage->id, $plan['delete']), true);
        $diperbarui = array_fill_keys(array_map(fn ($u) => $u['stage']->id, $plan['update']), true);

        // Posisi yang dipegang baris yang tidak bergerak (termasuk di luar lingkup sinkron).
        $tetap = [];
        foreach (ListingStage::query()
            ->whereIn('listing_date_time', array_unique(array_map(fn ($u) => Carbon::parse($u['attributes']['listing_date_time'])->format('Y-m-d H:i:s'), $pindah)))
            ->whereIn(DB::raw('TRIM(conveyor)'), array_unique(array_map(fn ($u) => trim((string) $u['attributes']['conveyor']), $pindah)))
            ->get() as $stage) {
            if (!isset($dihapus[$stage->id]) && !isset($diperbarui[$stage->id])) {
                $tetap[$this->slotOf($stage->getAttributes())] = true;
            }
        }

        // Menahan satu baris mengembalikannya ke posisi lama, yang mungkin sedang dituju baris
        // lain: diulang sampai tidak ada yang bertabrakan. Setiap putaran menahan satu baris.
        do {
            $bentrok = null;
            $terisi  = $tetap;

            // Baris yang tidak pindah posisi memegang tempatnya lebih dulu.
            foreach ($plan['update'] as $u) {
                if ($posisi($u) === $this->slotOf($u['stage']->getAttributes())) {
                    $terisi[$posisi($u)] = true;
                }
            }
            foreach ($plan['update'] as $i => $u) {
                if ($posisi($u) === $this->slotOf($u['stage']->getAttributes())) {
                    continue;
                }
                if (isset($terisi[$posisi($u)])) {
                    $bentrok = $i;
                    break;
                }
                $terisi[$posisi($u)] = true;
            }

            if ($bentrok !== null) {
                $u     = $plan['update'][$bentrok];
                $stage = $u['stage'];
                $hanyaSeq = !isset($u['fields']['assycode'])
                    && (int) ($u['attributes']['shift'] ?? 0) === (int) $stage->shift;

                $plan['warnings'][] = $this->labelListing($stage->assy, $stage)
                    . ': seq ' . (int) $stage->seq . ' di SIREP menjadi ' . (int) $u['attributes']['seq']
                    . ', tetapi posisi itu masih dipakai listing lain dengan assy code yang sama'
                    . ($hanyaSeq ? '. Urutannya dibiarkan, isi lainnya tetap diperbarui.' : '. Perubahannya belum diterapkan. Mohon periksa listing ganda di SIREP.');

                if ($hanyaSeq) {
                    $u['attributes']['seq'] = $stage->seq;
                    unset($u['fields']['seq']);
                }
                if (!$hanyaSeq || $u['fields'] === []) {
                    unset($plan['update'][$bentrok]);
                    $tetap[$this->slotOf($stage->getAttributes())] = true;
                    $plan['skipped']++;
                } else {
                    $plan['update'][$bentrok] = $u;
                }
            }
        } while ($bentrok !== null);

        $plan['update'] = array_values($plan['update']);
    }

    /**
     * Baris baru yang posisinya (uq_listing_stage) masih dipegang baris staging lain sesudah
     * rencana dijalankan tidak ditambahkan — mis. SIREP memuat dua listing dengan assy code
     * dan seq yang sama. Satu baris seperti itu dulu membatalkan seluruh sinkronisasi.
     *
     * Posisi dibaca langsung dari staging, bukan dari baris dalam lingkup: baris di luar
     * lingkup sinkron (conveyor gagal diambil, listing manual) tetap memegang posisinya.
     */
    private function dropSlotConflicts(array &$plan): void
    {
        if ($plan['insert'] === []) {
            return;
        }

        $dihapus    = array_fill_keys(array_map(fn ($stage) => $stage->id, $plan['delete']), true);
        $diperbarui = [];

        foreach ($plan['update'] as $u) {
            $diperbarui[$u['stage']->id] = $u['attributes'];
        }

        // Tanggal dan conveyor baris yang diperbarui tidak pernah berubah (keduanya bagian
        // kunci), jadi baris yang bisa berebut posisi dengan baris baru pasti ada di sini.
        $sePosisi = ListingStage::query()
            ->whereIn('listing_date_time', array_unique(array_map(
                fn ($a) => Carbon::parse($a['listing_date_time'])->format('Y-m-d H:i:s'),
                $plan['insert']
            )))
            ->whereIn(DB::raw('TRIM(conveyor)'), array_unique(array_map(
                fn ($a) => trim((string) $a['conveyor']),
                $plan['insert']
            )))
            ->get();

        $terisi = [];

        foreach ($sePosisi as $stage) {
            if (!isset($dihapus[$stage->id])) {
                $terisi[$this->slotOf($diperbarui[$stage->id] ?? $stage->getAttributes())] = true;
            }
        }

        $sisa = [];

        foreach ($plan['insert'] as $attributes) {
            $slot = $this->slotOf($attributes);

            if (isset($terisi[$slot])) {
                $plan['warnings'][] = $this->labelListing($attributes['assy'] ?? '-', $attributes)
                    . ' (id SIREP ' . ($attributes['id_listing'] ?? '-') . ') tidak ditambahkan: assy code '
                    . trim((string) $attributes['assycode']) . ' seq ' . (int) $attributes['seq']
                    . ' pada tanggal dan conveyor itu sudah dipakai listing lain. Mohon periksa listing ganda di SIREP.';
                continue;
            }

            $terisi[$slot] = true;
            $sisa[]        = $attributes;
        }

        $plan['insert'] = $sisa;
    }

    /**
     * Posisi baris menurut uq_listing_stage. Kolatenya tidak membedakan huruf besar/kecil
     * maupun spasi di akhir, jadi keduanya dinormalkan.
     *
     * @param  array<string, mixed>  $row  Atribut baris masuk, atau getAttributes() baris staging
     */
    private function slotOf(array $row): string
    {
        return implode('|', [
            Carbon::parse($row['listing_date_time'])->format('Y-m-d H:i:s'),
            mb_strtoupper(trim((string) $row['conveyor'])),
            mb_strtoupper(trim((string) $row['assycode'])),
            (int) ($row['shift'] ?? 0),
            (int) $row['seq'],
            $this->adapter->sourceOf($row),
        ]);
    }

    /**
     * Baris baru yang id SIREP-nya sudah ada di staging pada tanggal/conveyor lain berarti
     * listing itu dipindah PPC. Baris lama yang belum terlindungi dihapus dan baris baru
     * ditambahkan. Bila baris lama sudah terlindungi, baris baru TIDAK ditambahkan —
     * listing itu sudah dijadwalkan dan dikunci di tempat lamanya, dan menambahkannya lagi
     * berarti memproduksinya dua kali.
     *
     * Conveyor per CO kebalikannya: saldonya qty listing dikurangi yang sudah di-generate, jadi
     * baris lama dinolkan dan baris baru ditambahkan penuh. Kalau tidak, qty-nya hilang begitu
     * tanggal lamanya keluar dari rentang sinkron.
     *
     * @param  array<string, array<string, mixed>>  $baru     Baris masuk tanpa padanan kunci
     * @param  array<int, bool>                     $sudahDiputuskan  Diisi id staging yang sudah diputuskan nasibnya
     */
    private function planMoves(array $baru, array &$plan, array &$sudahDiputuskan): void
    {
        $perSumber = [];

        foreach ($baru as $attributes) {
            $id = (int) ($attributes['id_listing'] ?? 0);

            if ($id > 0) {
                $perSumber[$this->adapter->sourceOf($attributes)][] = $id;
            }
        }

        $lamaPerId = [];

        foreach ($perSumber as $sumber => $ids) {
            $rows = ListingStage::where('source', $sumber)->whereIn('id_listing', array_unique($ids))->get();

            foreach ($rows as $stage) {
                $lamaPerId[$sumber . '|' . $stage->id_listing][] = $stage;
            }
        }

        foreach ($baru as $attributes) {
            $id   = (int) ($attributes['id_listing'] ?? 0);
            $lama = $id > 0 ? ($lamaPerId[$this->adapter->sourceOf($attributes) . '|' . $id] ?? []) : [];

            if ($lama === []) {
                $plan['insert'][] = $attributes;
                continue;
            }

            $tujuan     = Carbon::parse($attributes['listing_date_time'])->format('d/m/Y')
                . ' conveyor ' . trim((string) $attributes['conveyor']);
            $terlindung = array_filter($lama, fn ($stage) => $this->isProtected($stage));

            foreach ($lama as $stage) {
                $sudahDiputuskan[$stage->id] = true;
            }

            $diSaldo = array_filter($terlindung, fn ($stage) => $this->dihitungPerCo($stage));

            if (count($diSaldo) < count($terlindung)) {
                $asal = reset($terlindung);
                $plan['warnings'][] = $this->labelListing($asal->assy, $asal)
                    . " dipindah PPC ke {$tujuan} setelah jadwalnya diverifikasi. Listing tetap di tempat lama "
                    . 'agar tidak dijadwalkan dua kali — unverify jadwal lama bila pemindahan ini harus diikuti.';
                continue;
            }

            foreach ($diSaldo as $stage) {
                $this->nolkan($stage, "dipindah PPC ke {$tujuan}", $plan);
            }

            foreach (array_diff_key($lama, $diSaldo) as $stage) {
                $plan['delete'][]          = $stage;
                $plan['moved'][$stage->id] = "dipindah PPC ke {$tujuan}";
            }

            $plan['insert'][] = $attributes;
        }
    }

    /**
     * Tentukan baris yang sudah tidak ada di sumber dan boleh dihapus.
     *
     * @param  array<string, ListingStage>  $missing
     * @param  array<string, ListingStage>  $existing
     * @param  array<string, array<string, mixed>>  $incoming
     */
    private function planDeletions(array $missing, array $existing, array $incoming, array &$plan): void
    {
        if ($missing === []) {
            return;
        }

        // Kumpulkan calon penghapusan per conveyor agar pengaman dapat dievaluasi
        // per conveyor, bukan sekaligus untuk seluruh rentang.
        $candidates = [];

        foreach ($missing as $stage) {
            $candidates[trim((string) $stage->conveyor)][] = $stage;
        }

        $incomingPerConveyor = [];

        foreach ($incoming as $attributes) {
            $conveyor = trim((string) $attributes['conveyor']);
            $incomingPerConveyor[$conveyor] = ($incomingPerConveyor[$conveyor] ?? 0) + 1;
        }

        $existingPerConveyor = [];

        foreach ($existing as $stage) {
            $conveyor = trim((string) $stage->conveyor);
            $existingPerConveyor[$conveyor] = ($existingPerConveyor[$conveyor] ?? 0) + 1;
        }

        $maxShrink       = (int) config('sirep.reconcile.max_shrink_percent', 50);
        $skipDeleteEmpty = (bool) config('sirep.reconcile.skip_delete_on_empty', true);

        foreach ($candidates as $conveyor => $stages) {
            $incomingCount = $incomingPerConveyor[$conveyor] ?? 0;
            $existingCount = $existingPerConveyor[$conveyor] ?? 0;

            // Pengaman 1 — API tidak mengembalikan apa pun untuk conveyor ini,
            // padahal staging berisi data. Lebih mungkin gangguan daripada
            // pembatalan massal.
            if ($skipDeleteEmpty && $incomingCount === 0 && $existingCount > 0) {
                $plan['warnings'][] = "Conveyor {$conveyor}: API tidak mengembalikan baris apa pun, "
                    . "{$existingCount} baris staging dibiarkan (tidak dihapus). Mohon diperiksa manual.";
                continue;
            }

            // Pengaman 2 — penyusutan jumlah baris tidak wajar.
            if ($existingCount > 0 && $maxShrink > 0) {
                $shrinkPercent = (int) round((1 - ($incomingCount / $existingCount)) * 100);

                if ($shrinkPercent > $maxShrink) {
                    $plan['warnings'][] = "Conveyor {$conveyor}: jumlah baris dari API turun {$shrinkPercent}% "
                        . "({$existingCount} -> {$incomingCount}), melewati batas {$maxShrink}%. "
                        . 'Penghapusan dibatalkan untuk conveyor ini.';
                    continue;
                }
            }

            foreach ($stages as $stage) {
                $terlindung = $this->isProtected($stage);

                if ($terlindung && $this->dihitungPerCo($stage)) {
                    $this->nolkan($stage, 'dibatalkan atau dipindah di SIREP', $plan);
                    continue;
                }

                if ($terlindung) {
                    $plan['warnings'][] = $this->labelListing($stage->assy, $stage)
                        . ' sudah dibatalkan di SIREP tetapi jadwalnya sudah terkunci atau kanbannya '
                        . 'sudah tercetak — tidak dihapus.';
                    continue;
                }

                $plan['delete'][] = $stage;
            }
        }
    }

    /**
     * Baris staging dalam lingkup sinkronisasi, di-key dengan kunci identitas
     * yang sama seperti baris masuk.
     *
     * Satu kunci bisa muncul lebih dari sekali pada data lama: sinkron berkunci seq
     * menambahkan baris baru setiap kali PPC mengubah seq listing yang jadwalnya sudah
     * terkunci. Baris yang terlindungi diutamakan sebagai wakil kunci; sisanya
     * dikembalikan sebagai `duplicates`.
     *
     * @param  array<int, string>|null  $scopeConveyors
     * @return array{keyed: array<string, ListingStage>, duplicates: array<int, ListingStage>}
     */
    private function existingInScope(Carbon $from, Carbon $to, ?array $scopeConveyors): array
    {
        // Listing manual tidak ada di SIREP; ikut dicocokkan berarti terhapus sebagai
        // "dibatalkan" atau tertimpa baris SIREP yang kebetulan berkunci sama.
        $query = ListingStage::fromSirep()->whereBetween('listing_date_time', [$from, $to]);

        if ($scopeConveyors !== null) {
            // Conveyor yang gagal diambil tidak masuk lingkup sama sekali.
            if ($scopeConveyors === []) {
                return ['keyed' => [], 'duplicates' => []];
            }

            $query->whereIn(DB::raw('TRIM(conveyor)'), $scopeConveyors);
        }

        $perKunci = [];

        foreach ($query->orderBy('id')->get() as $stage) {
            $perKunci[$this->adapter->keyOfModel($stage)][] = $stage;
        }

        $keyed      = [];
        $duplicates = [];

        foreach ($perKunci as $key => $stages) {
            if (count($stages) > 1) {
                // Wakil kunci: yang terlindungi lebih dulu, lalu yang tertua.
                usort($stages, fn ($a, $b) => [(int) !$this->isProtected($a), $a->id]
                                          <=> [(int) !$this->isProtected($b), $b->id]);
            }

            $keyed[$key] = array_shift($stages);
            array_push($duplicates, ...$stages);
        }

        return ['keyed' => $keyed, 'duplicates' => $duplicates];
    }

    /**
     * Kunci baris master conveyor yang tersentuh sinkronisasi, urut id.
     *
     * @param  array<string, array<string, mixed>>  $incoming
     * @param  array<int, string>|null  $scopeConveyors
     */
    private function lockConveyors(array $incoming, ?array $scopeConveyors): void
    {
        $names = collect($scopeConveyors ?? [])
            ->merge(array_map(fn ($a) => trim((string) $a['conveyor']), $incoming))
            ->filter()
            ->unique()
            ->values();

        if ($names->isEmpty()) {
            return;
        }

        MasterConveyor::whereIn('conveyor', $names)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * Baris yang qty-nya ikut hitungan saldo generate per CO: milik conveyor per CO dan
     * bertanggal sejak conveyor itu pindah mode (lihat SaldoService::fromDate).
     */
    private function dihitungPerCo(ListingStage $stage): bool
    {
        $this->sejakPerCo ??= MasterConveyor::withoutGlobalScope('restrictedByArea')
            ->where('generate_mode', MasterConveyor::MODE_PER_CO)
            ->get()
            ->mapWithKeys(fn ($c) => [trim((string) $c->conveyor) => app(SaldoService::class)->fromDate($c)])
            ->all();

        $sejak = $this->sejakPerCo[trim((string) $stage->conveyor)] ?? null;

        return $sejak !== null && Carbon::parse($stage->listing_date_time)->format('Y-m-d') >= $sejak;
    }

    /**
     * Permintaan listing per CO yang sudah di-generate tidak berlaku lagi di tempat ini. Barisnya
     * tetap ada karena dipakai jadwal, tetapi qty-nya 0, sehingga yang sudah keluar mengurangi
     * generate berikutnya untuk assy yang sama.
     */
    private function nolkan(ListingStage $stage, string $sebab, array &$plan): void
    {
        if ((int) $stage->qty === 0) {
            return;
        }

        $plan['update'][] = [
            'stage'      => $stage,
            'attributes' => array_intersect_key($stage->getAttributes(), array_flip(
                ['listing_date_time', 'conveyor', 'assycode', 'shift', 'seq', 'source']
            )) + ['qty' => 0],
            'fields'     => ['qty' => [$stage->qty, 0]],
            'protected'  => true,
        ];
        $plan['warnings'][] = $this->labelListing($stage->assy, $stage) . " {$sebab} sesudah di-generate. "
            . 'Qty-nya di sini dijadikan 0; yang sudah di-generate mengurangi generate berikutnya untuk assy ini.';
    }

    /**
     * Baris staging dilindungi bila terikat jadwal yang terkunci/terverifikasi
     * ATAU sudah memiliki kanban tercetak.
     *
     * Penjaga kanban mencegah rantai FK ON DELETE CASCADE
     * (listing_stage -> assy_schedule -> assy_schedule_circuit/shikake) menghapus
     * daftar kanban yang sudah dicetak, meskipun penanda kunci jadwalnya tidak konsisten.
     */
    private function isProtected(ListingStage $stage): bool
    {
        return DB::table('assy_schedule')
            ->where('listing_id', $stage->id)
            ->where(function ($q) {
                $q->where('is_lock', '!=', 0)
                    ->orWhereExists(function ($k) {
                        $k->select(DB::raw(1))
                            ->from('assy_schedule_circuit')
                            ->whereColumn('assy_schedule_circuit.assy_schedule_id', 'assy_schedule.id');
                    })
                    ->orWhereExists(function ($k) {
                        $k->select(DB::raw(1))
                            ->from('assy_schedule_shikake')
                            ->whereColumn('assy_schedule_shikake.assy_schedule_id', 'assy_schedule.id');
                    });
            })
            ->exists();
    }

    /**
     * "Listing 24012-7YA1B (B3-ENG, 26/10/2026)"
     *
     * @param  ListingStage|array<string, mixed>  $row
     */
    private function labelListing(?string $assy, $row): string
    {
        $conveyor = trim((string) ($row instanceof ListingStage ? $row->conveyor : ($row['conveyor'] ?? '')));
        $tanggal  = $row instanceof ListingStage ? $row->listing_date_time : ($row['listing_date_time'] ?? null);

        return 'Listing ' . ($assy ?: '-') . " ({$conveyor}, "
            . ($tanggal ? Carbon::parse($tanggal)->format('d/m/Y') : '-') . ')';
    }

    private function fieldLabel(string $field): string
    {
        return [
            'id_listing' => 'id SIREP',
            'seq'        => 'seq',
            'assycode'   => 'assy code',
            'assy'       => 'assy',
            'qty'        => 'qty',
            'carline'    => 'carline',
            'snp'        => 'SNP',
            'snpa'       => 'SNP alternatif',
            'plt'        => 'palet',
            'mode'       => 'pengiriman',
        ][$field] ?? $field;
    }

    private function nilai($value): string
    {
        return $value === null || $value === '' ? '-' : (string) $value;
    }

    /**
     * Statistik sinkronisasi.
     *
     * Pada mode API tidak ada tabel sumber yang dapat dibaca langsung, sehingga
     * `latest_in_listing` hanya terisi bila jalur database lama masih tersedia.
     */
    public function getSyncStatistics()
    {
        // Statistik sinkronisasi: listing manual bukan hasil sinkron, jadi tidak dihitung.
        $latestInStage = ListingStage::fromSirep()->orderBy('listing_date_time', 'desc')->first();
        $totalInStage  = ListingStage::fromSirep()->count();

        $latestInListing = null;

        if ($this->source->name() === 'db') {
            try {
                $latest = Listing::orderBy('time', 'desc')->first();
                $latestInListing = $latest?->time;
            } catch (\Throwable $e) {
                Log::warning('Tidak dapat membaca statistik dari database listing', ['error' => $e->getMessage()]);
            }
        }

        return [
            'source'            => $this->source->name(),
            'latest_in_listing' => $latestInListing,
            'latest_in_stage'   => $latestInStage ? $latestInStage->listing_date_time : null,
            'total_in_stage'    => $totalInStage,
        ];
    }
}
