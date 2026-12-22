<?php

namespace App\Services;

use App\Models\ArsipLog;
use App\Models\MasterConveyor;
use App\Models\SaldoPindahan;
use App\Support\MysqlDump;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Arsip data 1 bulan (keputusan 22-12-2026): data transaksi sebelum tanggal 1 bulan lalu
 * dipindahkan ke file .sql.gz lalu dihapus dari database. Sisa saldo generate per CO dari
 * listing yang diarsip dibawa sebagai saldo pindahan, sehingga saldo tidak hangus atau
 * ganda. Rancangan: docs/SIMULASI_GENERATE_KANBAN_PER_CO/rencana.html#arsip.
 *
 * Yang diarsip, untuk batas B:
 *   listing   (La) listing_stage sebelum B yang TIDAK dipakai jadwal sejak B. Listing yang
 *                  masih dipakai jadwal sesudah batas ditahan (bersama jadwal lamanya) dan
 *                  ikut diarsip bulan berikutnya: tidak ada acuan yang perlu dipindah, dan
 *                  FK CASCADE listing -> jadwal -> kanban tidak pernah menyentuh data aktif.
 *   pindahan  (Pa) saldo_pindahan lama yang tidak dipakai jadwal sejak B (digabung ke yang baru).
 *   jadwal    (S)  assy_schedule sebelum B yang sumbernya diarsip (atau tanpa sumber).
 *   kanban         assy_schedule_circuit/shikake milik jadwal S.
 *   ledger         kanban_generation_log: hanya AWALAN urutan per item (lihat titik()).
 *   log            addition/defect sebelum B.
 *   generate       kanban_generation sebelum B yang tidak dipakai jadwal/ledger tersisa.
 *   draft          generate_draft sebelum B.
 * Mutasi ledger dan log yang diarsip dilipat ke saldo_pembuka_arsip, sehingga cek integritas
 * saldo sesudah arsip sama persis dengan sebelumnya.
 *
 * Jaminan: tidak ada baris yang terhapus tanpa salinan di file. Setiap kondisi dibatasi id
 * tertinggi saat titik potong dihitung, id jadwal/listing/saldo pindahan/generate yang masuk
 * file disimpan dan yang dihapus selalu irisannya dengan yang masih memenuhi syarat, dan file
 * dibaca ulang serta dihitung sebelum dianggap lengkap.
 *
 * Urutan: rencana -> file (dicek) -> hapus kanban per batch -> satu transaksi ledger+log+saldo
 * pembuka -> satu transaksi saldo pindahan + hapus jadwal/listing, dengan saldo per conveyor ×
 * assy sebelum = sesudah (beda = batal) -> catatan generate yang sudah tidak dirujuk. Jadwal
 * yang berubah selama arsip (kanban baru, sumbernya dipakai lagi) ditahan bersama sumbernya
 * sampai arsip berikutnya. Arsip yang terhenti sesudah mulai menghapus dilanjutkan dengan
 * file, titik potong, dan daftar id yang sama.
 */
class ArsipService
{
    /** Kunci eksklusif (cache lock): dua arsip tidak pernah berjalan bersamaan. */
    public const KUNCI = 'kanban-arsip';
    private const KUNCI_DETIK = 7200;

    /** Cache hasil pratinjau (query berat) per batas. */
    public const CACHE_PRATINJAU = 'kanban-arsip-pratinjau:';

    /** Urutan tabel di file dan di laporan. */
    public const TABEL = [
        'listing_stage', 'saldo_pindahan', 'assy_schedule', 'assy_schedule_circuit', 'assy_schedule_shikake',
        'kanban_generation_log', 'kanban_generation', 'generate_draft',
        'addition_log_circuit', 'addition_log_shikake', 'defect_log_circuit', 'defect_log_shikake',
    ];

    /** Log addition/defect => kolom tanggal bisnisnya. */
    private const TABEL_LOG = [
        'addition_log_circuit' => 'addition_date',
        'addition_log_shikake' => 'addition_date',
        'defect_log_circuit'   => 'defect_date',
        'defect_log_shikake'   => 'defect_date',
    ];

    /** Himpunan yang keanggotaannya bisa berubah sesudah file dibuat: id-nya disimpan. */
    private const HIMPUNAN = [
        'jadwal'     => 'assy_schedule',
        'listing'    => 'listing_stage',
        'pindahan'   => 'saldo_pindahan',
        'generation' => 'kanban_generation',
    ];

    public function __construct(
        private readonly SaldoService $saldo,
        private readonly BalanceIntegrityService $integritas,
    ) {
    }

    /** Batas bawaan: tanggal 1 bulan lalu. Database selalu berisi bulan lalu utuh + bulan ini. */
    public function batasDefault(?Carbon $now = null): string
    {
        return ($now ?? now())->copy()->startOfMonth()->subMonthNoOverflow()->format('Y-m-d');
    }

    /** @throws \InvalidArgumentException */
    public function validasiBatas(string $batas): string
    {
        $tgl = Carbon::createFromFormat('Y-m-d', $batas);
        if (!$tgl || $tgl->format('Y-m-d') !== $batas) {
            throw new \InvalidArgumentException("Batas tidak sah: {$batas} (format Y-m-d).");
        }
        if ($batas > $this->batasDefault()) {
            throw new \InvalidArgumentException(
                "Batas {$batas} terlalu baru: data yang disimpan minimal sejak {$this->batasDefault()} (bulan lalu utuh)."
            );
        }

        return $batas;
    }

    /**
     * Titik potong yang dihitung SEKALI per arsip dan disimpan di arsip_log, supaya file dan
     * penghapusan (juga saat dilanjutkan) memakai kondisi yang persis sama.
     *
     *  maks       id tertinggi tiap tabel. Semua kondisi dibatasi id ini: baris yang dibuat
     *             sesudah file tidak pernah ikut terhapus.
     *  ledger_id  BalanceIntegrityService mengurutkan ledger per item: baris verifikasi
     *             (tanggal, shift, id) lalu baris per CO (id). Baris per CO sebelum batas hanya
     *             dihapus bila id-nya lebih kecil dari baris per CO pertama yang jadwalnya ATAU
     *             waktu dibuatnya sejak batas: generate untuk 1 Des bisa dibuat sebelum generate
     *             30 Nov S2, dan generate 30 Nov S2 bisa dibuat lewat tengah malam (dibaca Balance
     *             Report 1 Des menurut created_at). Karena id naik menurut waktu, yang terhapus
     *             selalu awalan urutan.
     *  campur     conveyor yang punya ledger verifikasi sejak batas (pernah kembali dari per CO
     *             ke verifikasi): ledger per CO-nya tidak disentuh, karena di urutan itu baris
     *             per CO datang SESUDAH baris verifikasi yang tersisa.
     *
     * @return array{ledger_id:int|null, campur:array<int,int>, maks:array<string,int>}
     */
    public function titik(string $batas): array
    {
        $b = $this->validasiBatas($batas);

        $ledgerId = DB::table('kanban_generation_log')->whereNotNull('generation_id')
            ->where(fn ($q) => $q->where('schedule_date', '>=', $b)->orWhere('created_at', '>=', "{$b} 00:00:00"))
            ->min('id');
        $campur = DB::table('kanban_generation_log')->whereNull('generation_id')->where('schedule_date', '>=', $b)
            ->whereIn('conveyor_id', DB::table('kanban_generation_log')->select('conveyor_id')->whereNotNull('generation_id'))
            ->distinct()->pluck('conveyor_id')->map(fn ($v) => (int) $v)->sort()->values()->all();

        $maks = [];
        foreach (self::TABEL as $tabel) {
            $maks[$tabel] = (int) (DB::table($tabel)->max('id') ?? 0);
        }

        return ['ledger_id' => $ledgerId !== null ? (int) $ledgerId : null, 'campur' => $campur, 'maks' => $maks];
    }

    /**
     * Baris kanban_generation_log yang diarsip (tanpa subquery ke tabelnya sendiri: dipakai di
     * DELETE). Batas id ditulis "id + 0" supaya DELETE memakai index tanggal, bukan memindai PK
     * sampai id tertinggi: pindaian PK mengunci SEMUA baris ledger (juga bulan berjalan) sampai
     * transaksi selesai, sehingga verifikasi dan generate di semua conveyor ikut menunggu.
     */
    private function ledgerDiarsip(string $b, array $titik): string
    {
        $perCo = $titik['ledger_id'] !== null ? '(id + 0) < ' . (int) $titik['ledger_id'] : '1 = 1';
        if ($titik['campur']) {
            $perCo .= ' AND conveyor_id NOT IN (' . implode(',', array_map('intval', $titik['campur'])) . ')';
        }

        return '(id + 0) <= ' . (int) ($titik['maks']['kanban_generation_log'] ?? 0)
            . " AND schedule_date < '{$b}' AND (generation_id IS NULL OR ({$perCo}))";
    }

    /**
     * Kondisi SQL tiap tabel. Hanya berisi literal yang sudah divalidasi (tanggal dan angka),
     * tanpa kolom TIMESTAMP: mysqldump memakai zona waktu UTC, aplikasi zona waktu server, jadi
     * perbandingan TIMESTAMP akan memilih baris yang berbeda di file dan di database.
     *
     * @return array<string, string>  urut seperti self::TABEL
     */
    public function kondisi(string $batas, array $titik): array
    {
        $b = $this->validasiBatas($batas);
        // "id + 0" (bukan "id"): batas id pada PRIMARY KEY membuat MariaDB memindai tabel lewat
        // PK lalu menjalankan subquery per baris (hitung kanban circuit 1,5 juta baris: >10 menit).
        // Dengan id + 0 rencananya tetap semi-join lewat index yang dipakai subquery (±1 detik).
        $m = fn (string $tabel) => '(id + 0) <= ' . (int) ($titik['maks'][$tabel] ?? 0);

        $la = $m('listing_stage') . " AND listing_date_time < '{$b}' AND id NOT IN (SELECT listing_id FROM assy_schedule "
            . "WHERE schedule >= '{$b}' AND listing_id IS NOT NULL)";
        // Saldo pindahan yang dibuat arsip dengan batas yang sama belum ikut: sumbernya memang
        // sebelum batas itu, dan baru digabung lagi oleh arsip bulan berikutnya.
        $pa = $m('saldo_pindahan') . " AND batas_tanggal < '{$b}' AND id NOT IN (SELECT saldo_pindahan_id FROM assy_schedule "
            . "WHERE schedule >= '{$b}' AND saldo_pindahan_id IS NOT NULL)";
        $s  = $m('assy_schedule') . " AND schedule < '{$b}' AND (listing_id IN (SELECT id FROM listing_stage WHERE {$la}) "
            . "OR saldo_pindahan_id IN (SELECT id FROM saldo_pindahan WHERE {$pa}) "
            . "OR (listing_id IS NULL AND saldo_pindahan_id IS NULL))";
        $l  = $this->ledgerDiarsip($b, $titik);
        // Catatan generate ditahan selama masih dipakai jadwal yang tersisa (bukan S) atau
        // ledger yang tersisa. NOT IN memakai daftar id, bukan NOT (kondisi): kondisi dengan
        // kolom NULL bernilai NULL, dan NOT (NULL) membuang baris yang seharusnya ditahan.
        $g  = $m('kanban_generation') . " AND schedule_date < '{$b}'"
            . " AND id NOT IN (SELECT generation_id FROM assy_schedule WHERE generation_id IS NOT NULL"
            . " AND id NOT IN (SELECT id FROM assy_schedule WHERE {$s}))"
            . " AND id NOT IN (SELECT generation_id FROM kanban_generation_log WHERE generation_id IS NOT NULL"
            . " AND id NOT IN (SELECT id FROM kanban_generation_log WHERE {$l}))";

        $hasil = [
            'listing_stage'         => $la,
            'saldo_pindahan'        => $pa,
            'assy_schedule'         => $s,
            'assy_schedule_circuit' => $m('assy_schedule_circuit') . " AND assy_schedule_id IN (SELECT id FROM assy_schedule WHERE {$s})",
            'assy_schedule_shikake' => $m('assy_schedule_shikake') . " AND assy_schedule_id IN (SELECT id FROM assy_schedule WHERE {$s})",
            'kanban_generation_log' => $l,
            'kanban_generation'     => $g,
            'generate_draft'        => $m('generate_draft') . " AND schedule_date < '{$b}'",
        ];
        foreach (self::TABEL_LOG as $tabel => $kolom) {
            $hasil[$tabel] = $m($tabel) . " AND `{$kolom}` < '{$b}'";
        }

        return array_replace(array_flip(self::TABEL), $hasil);
    }

    /**
     * Apa yang akan diarsip, tanpa mengubah apa pun. $denyut dipanggil sesudah setiap tabel,
     * supaya arsip yang sedang berjalan tidak dianggap mati selama hitungan ini.
     *
     * @return array{batas:string, titik:array, jumlah:array<string,int>, ditahan:array{listing:int,jadwal:int},
     *               pindahan:array<int,array{conveyor:string,assy:int,qty:int}>, ids:array<string,array<int,int>>}
     */
    public function rencana(string $batas, ?array $titik = null, ?callable $denyut = null): array
    {
        $titik ??= $this->titik($batas);
        $kondisi = $this->kondisi($batas, $titik);
        $jumlah  = [];
        foreach ($kondisi as $tabel => $where) {
            $jumlah[$tabel] = (int) DB::table($tabel)->whereRaw($where)->count();
            if ($denyut) {
                $denyut();
            }
        }

        $ids = $this->himpunan($kondisi);
        // Listing yang sudah diproduksi (jadwal terkunci atau ada kanban), dicatat SEBELUM
        // kanban dihapus: penandanya membuat sinkron menolak listing itu bila PPC memindahkannya
        // ke tanggal baru, sama seperti listing terlindung yang dipindah sebelum diarsip.
        $ids['listing_tahan'] = $this->listingTerlindung($ids['listing']);

        $pindahan = [];
        foreach ($this->hitungPindahan($this->conveyorPerCo($this->idConveyorPerCo(), false), $ids['listing'], $ids['pindahan'])['baru'] as $perAssy) {
            $pindahan[] = [
                'conveyor' => $perAssy['_conveyor'],
                'assy'     => count($perAssy) - 1,
                'qty'      => array_sum(array_map(fn ($a) => is_array($a) ? $a['qty'] : 0, $perAssy)),
            ];
        }

        return [
            'batas'    => $batas,
            'titik'    => $titik,
            'jumlah'   => $jumlah,
            'ditahan'  => [
                'listing' => (int) DB::table('listing_stage')->where('listing_date_time', '<', $batas)->count() - $jumlah['listing_stage'],
                'jadwal'  => (int) DB::table('assy_schedule')->where('schedule', '<', $batas)->count() - $jumlah['assy_schedule'],
            ],
            'pindahan' => $pindahan,
            'ids'      => $ids,
        ];
    }

    /**
     * Jalankan arsip. $lapor(string) menerima pesan kemajuan.
     *
     * @throws \Throwable  arsip_log ditandai gagal lebih dulu
     */
    public function jalankan(string $batas, ?int $userId = null, ?callable $lapor = null, bool $optimize = false): ArsipLog
    {
        $lapor ??= function (string $pesan) {
        };
        $this->validasiBatas($batas);

        if (!config('arsip.aktif')) {
            throw $this->tidakMulai($batas, $userId, 'Arsip belum diaktifkan. Isi KANBAN_ARSIP_AKTIF=true di .env lalu php artisan config:clear.');
        }

        $kunci = Cache::lock(self::KUNCI, self::KUNCI_DETIK);
        if (!$kunci->get()) {
            if ($lain = ArsipLog::berjalan()) {
                throw new \RuntimeException("Arsip #{$lain->id} sedang berjalan sejak {$lain->mulai_at?->format('d-m-Y H:i')}.");
            }
            throw $this->tidakMulai($batas, $userId, 'Arsip lain sedang berjalan atau baru saja terhenti; kuncinya lepas sendiri paling lambat 2 jam.');
        }

        try {
            return $this->jalankanTerkunci($batas, $userId, $lapor, $optimize);
        } finally {
            $kunci->release();
        }
    }

    /**
     * Arsip yang tidak jadi mulai tetap dicatat di riwayat dan laravel.log: Task Scheduler dan
     * tombol di halaman Backup membuang keluaran perintahnya, jadi tanpa catatan ini arsip
     * bulanan bisa berbulan-bulan tidak jalan tanpa ada yang tahu.
     */
    private function tidakMulai(string $batas, ?int $userId, string $pesan): \RuntimeException
    {
        Log::error('Arsip data tidak dimulai', ['batas' => $batas, 'user_id' => $userId, 'alasan' => $pesan]);
        ArsipLog::create([
            'batas_tanggal' => $batas,
            'status'        => ArsipLog::GAGAL,
            'langkah'       => 'mulai',
            'pesan'         => $pesan,
            'user_id'       => $userId,
            'mulai_at'      => now(),
            'selesai_at'    => now(),
            'denyut_at'     => now(),
        ]);

        return new \RuntimeException($pesan);
    }

    private function jalankanTerkunci(string $batas, ?int $userId, callable $lapor, bool $optimize): ArsipLog
    {
        // Arsip batas yang sama yang terhenti SESUDAH mulai menghapus: lanjutkan memakai file,
        // titik potong, dan daftar id pertama. Yang terhenti sebelum menghapus dibuat ulang.
        $log = ArsipLog::where('batas_tanggal', $batas)
            ->where('status', '!=', ArsipLog::BERHASIL)
            ->whereIn('langkah', ['hapus_kanban', 'hapus_jadwal'])
            ->where('file_ok', true)
            ->orderByDesc('id')
            ->first();
        $lanjut = $log && !empty($log->jumlah['titik']) && is_array($log->ids);

        // File arsip yang mau dilanjutkan hilang: yang sudah terhapus tidak bisa dikembalikan,
        // tetapi sisanya tidak boleh ikut terhapus tanpa salinan. Tutup arsip itu dan mulai arsip
        // baru yang membuat file untuk data yang tersisa (tidak macet sampai bulan berikutnya).
        if ($lanjut && (!$log->file || !is_file($this->folder() . DIRECTORY_SEPARATOR . basename($log->file)))) {
            $log->update([
                'status'     => ArsipLog::GAGAL,
                'file_ok'    => false,
                'pesan'      => "File arsip {$log->file} hilang; data yang tersisa diarsip ulang dengan file baru.",
                'selesai_at' => now(),
            ]);
            $lapor($log->pesan);
            $lanjut = false;
        }

        // Proses yang mati di tengah jalan meninggalkan status "berjalan": tandai gagal.
        ArsipLog::where('status', ArsipLog::BERJALAN)
            ->when($lanjut, fn ($q) => $q->where('id', '!=', $log->id))
            ->update(['status' => ArsipLog::GAGAL, 'pesan' => 'Terhenti sebelum selesai (proses berhenti mendadak).', 'selesai_at' => now()]);

        if ($lanjut) {
            $log->update(['status' => ArsipLog::BERJALAN, 'pesan' => null, 'denyut_at' => now(), 'selesai_at' => null]);
            $lapor("Melanjutkan arsip #{$log->id} (langkah {$log->langkah}), file {$log->file}.");
        } else {
            $log = ArsipLog::create([
                'batas_tanggal' => $batas,
                'status'        => ArsipLog::BERJALAN,
                'langkah'       => 'rencana',
                'user_id'       => $userId,
                'mulai_at'      => now(),
                'denyut_at'     => now(),
            ]);
        }

        try {
            @set_time_limit(0);
            $jumlah = (array) ($log->jumlah ?? []);
            $titik  = $lanjut ? $jumlah['titik'] : $this->titik($batas);

            if ($lanjut) {
                $ids = $log->ids;
            } else {
                $rencana = $this->rencana($batas, $titik, fn () => $log->update(['denyut_at' => now()]));
                $lapor('Rencana: ' . json_encode($rencana['jumlah']));

                if (array_sum($rencana['jumlah']) === 0) {
                    $log->update([
                        'langkah'    => 'selesai',
                        'status'     => ArsipLog::BERHASIL,
                        'jumlah'     => ['titik' => $titik, 'db' => $rencana['jumlah']],
                        'selesai_at' => now(),
                        'denyut_at'  => now(),
                        'pesan'      => 'Tidak ada data sebelum ' . Carbon::parse($batas)->format('d-m-Y') . ' yang perlu diarsip.',
                    ]);
                    $lapor($log->pesan);

                    return $log->fresh();
                }

                $ids = $rencana['ids'];
                $log->update([
                    'langkah'   => 'file',
                    'jumlah'    => ['titik' => $titik, 'db' => $rencana['jumlah']],
                    'ids'       => $ids,
                    'denyut_at' => now(),
                ]);
                $file = $this->tulisFile($batas, $titik, $log, $lapor);

                $beda = [];
                foreach ($rencana['jumlah'] as $tabel => $n) {
                    if (($file['jumlah'][$tabel] ?? 0) !== $n) {
                        $beda[] = "{$tabel}: database {$n}, file " . ($file['jumlah'][$tabel] ?? 0);
                    }
                }
                // Yang tercatat di daftar id harus persis yang masuk file: himpunan dihitung
                // ulang sesudah file selesai dan harus sama dengan saat rencana.
                foreach ($this->himpunan($this->kondisi($batas, $titik)) as $jenis => $sekarang) {
                    if (array_values($sekarang) !== array_values($ids[$jenis])) {
                        $beda[] = "{$jenis} berubah selama file dibuat";
                    }
                }
                if ($beda) {
                    @unlink($file['path']);
                    throw new \RuntimeException('Isi file arsip tidak sama dengan database (data berubah saat dibuat?): '
                        . implode('; ', $beda) . '. Tidak ada yang dihapus; jalankan ulang.');
                }

                $jumlah = ['titik' => $titik, 'db' => $rencana['jumlah'], 'file' => $file['jumlah']];
                $log->update(['file' => basename($file['path']), 'file_ok' => true, 'jumlah' => $jumlah, 'denyut_at' => now()]);
                $lapor('File arsip lengkap: ' . basename($file['path']));
            }

            $kondisi = $this->kondisi($batas, $titik);
            $log->update(['langkah' => 'hapus_kanban', 'denyut_at' => now()]);
            // Hanya jadwal yang masuk file DAN masih akan diarsip: jadwal yang sekarang ditahan
            // (mis. listing-nya dipakai generate baru sesudah file dibuat) tetap utuh dengan kanbannya.
            $jadwalHapus = array_values(array_intersect($ids['jadwal'], $this->himpunan($kondisi)['jadwal']));
            $this->hapusKanban($jadwalHapus, $titik, $log, $lapor);
            $this->hapusLog($batas, $kondisi, $log, $lapor);

            $log->update(['langkah' => 'hapus_jadwal', 'denyut_at' => now()]);
            $saldo = $this->pindahkanSaldo($batas, $kondisi, $ids, $log, $lapor);
            $this->hapusGenerate($kondisi, $ids['generation'], $lapor);

            $log->update([
                'langkah'    => 'selesai',
                'status'     => ArsipLog::BERHASIL,
                'ids'        => null,
                'saldo'      => $saldo,
                'selesai_at' => now(),
                'denyut_at'  => now(),
                'pesan'      => sprintf('Arsip data sebelum %s selesai: %d kanban circuit, %d kanban shikake, %d jadwal, %d listing.',
                    Carbon::parse($batas)->format('d-m-Y'),
                    $jumlah['db']['assy_schedule_circuit'] ?? 0,
                    $jumlah['db']['assy_schedule_shikake'] ?? 0,
                    $saldo['jadwal_dihapus'],
                    $saldo['listing_dihapus']),
            ]);
            Cache::forget(self::CACHE_PRATINJAU . $batas);
            Cache::forget(self::CACHE_PRATINJAU . $this->batasDefault());
            Log::info('Arsip data selesai', ['arsip_log_id' => $log->id, 'batas' => $batas, 'saldo' => $saldo]);
        } catch (\Throwable $e) {
            $log->update(['status' => ArsipLog::GAGAL, 'pesan' => $e->getMessage(), 'selesai_at' => now()]);
            Log::error('Arsip data gagal', ['arsip_log_id' => $log->id, 'batas' => $batas, 'error' => $e->getMessage()]);

            throw $e;
        }

        $this->perbaruiStatistik($lapor);
        if ($optimize) {
            $this->optimize($lapor);
        }

        return $log->fresh();
    }

    // ── langkah ─────────────────────────────────────────────────────────────

    private function folder(): string
    {
        return rtrim((string) config('arsip.folder'), '\\/');
    }

    /**
     * File .sql.gz: CREATE TABLE (tanpa DROP, supaya tidak pernah bisa menimpa database yang
     * berjalan) lalu INSERT IGNORE satu baris per pernyataan, sehingga jumlah baris per tabel
     * bisa dihitung persis. File dibaca ulang dan dihitung lagi sebelum dianggap lengkap.
     *
     * @return array{path:string, jumlah:array<string,int>}
     */
    private function tulisFile(string $batas, array $titik, ArsipLog $log, callable $lapor): array
    {
        $exe = MysqlDump::find();
        if (!$exe) {
            throw new \RuntimeException('mysqldump tidak ditemukan. Isi MYSQLDUMP_PATH di .env.');
        }

        $folder = $this->folder();
        if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
            throw new \RuntimeException("Folder arsip tidak bisa dibuat: {$folder}");
        }

        // Sisa arsip yang mati mendadak (bisa ratusan MB). Aman dihapus: kunci arsip menjamin tidak
        // ada arsip lain yang sedang menulis di folder ini.
        foreach (array_merge(glob($folder . DIRECTORY_SEPARATOR . 'arsip_*.part.sql') ?: [], glob($folder . DIRECTORY_SEPARATOR . 'arsip_*.sql.gz.tmp') ?: []) as $sisa) {
            @unlink($sisa);
        }

        // Nomor arsip_log membuat nama file unik: dua arsip pada detik yang sama tidak boleh
        // saling menimpa (rename() di Windows menimpa file tujuan tanpa bertanya).
        $path = $folder . DIRECTORY_SEPARATOR . 'arsip_' . MysqlDump::database() . '_sebelum_'
            . str_replace('-', '', $batas) . '_' . now()->format('Ymd_His') . "_{$log->id}.sql.gz";
        if (file_exists($path)) {
            throw new \RuntimeException("File arsip sudah ada, tidak ditimpa: {$path}");
        }
        $tmp       = $path . '.tmp';
        $sementara = $path . '.part.sql';
        $gz        = gzopen($tmp, 'wb6');
        if (!$gz) {
            throw new \RuntimeException("File arsip tidak bisa ditulis: {$tmp}");
        }

        $kondisi = $this->kondisi($batas, $titik);
        $base    = MysqlDump::baseCommand($exe);
        $db      = escapeshellarg(MysqlDump::database());
        $tabel   = implode(' ', array_map('escapeshellarg', array_keys($kondisi)));
        $jumlah  = array_fill_keys(array_keys($kondisi), 0);
        $tulis   = function (string $teks) use ($gz) {
            if (gzwrite($gz, $teks) !== strlen($teks)) {
                throw new \RuntimeException('Gagal menulis file arsip (disk penuh?).');
            }
        };

        $perintah = [$base . ' --no-data --skip-add-drop-table --skip-triggers ' . $db . ' ' . $tabel];
        foreach ($kondisi as $t => $where) {
            // Satu INSERT per baris supaya jumlah baris bisa dihitung persis; --no-autocommit
            // membungkus tiap tabel dalam satu transaksi supaya pemulihannya tidak lambat.
            $perintah[] = $base . ' --no-create-info --skip-triggers --skip-extended-insert --insert-ignore --complete-insert --no-autocommit'
                . ' --where=' . escapeshellarg($where) . ' ' . $db . ' ' . escapeshellarg($t);
        }

        try {
            $tulis("-- ARSIP e-Kanban: data transaksi sebelum {$batas} (arsip_log #{$log->id}, " . now()->format('Y-m-d H:i:s') . ")\n"
                . "-- Untuk penelusuran: pulihkan ke database KOSONG/terpisah, bukan ke database yang berjalan.\n"
                . "-- CREATE TABLE tanpa DROP: bila tabelnya sudah ada, impor berhenti di baris pertama.\n"
                . "-- Data master tidak ikut; pulihkan backup penuh lebih dulu bila perlu nama/isi master.\n\n");

            // mysqldump menulis langsung ke file sementara (--result-file), BUKAN lewat pipe:
            // membaca pipe proc_open di PHP Windows sangat lambat (414 ribu baris: >7 menit
            // lewat pipe, ±9 detik lewat file, diukur 22-12-2026).
            foreach ($perintah as $i => $cmd) {
                $this->mysqldumpKeFile($cmd, $sementara);

                $in = fopen($sementara, 'rb');
                if (!$in) {
                    throw new \RuntimeException("Hasil mysqldump tidak bisa dibaca: {$sementara}");
                }
                while (($baris = fgets($in)) !== false) {
                    $tulis($baris);
                    if (($t = $this->tabelInsert($baris)) !== null) {
                        $jumlah[$t] = ($jumlah[$t] ?? 0) + 1;
                    }
                }
                fclose($in);
                @unlink($sementara);
                $log->update(['denyut_at' => now()]);
                if ($i > 0) {
                    $t = array_keys($kondisi)[$i - 1];
                    $lapor("File: {$t} {$jumlah[$t]} baris");
                }
            }

            if (!gzclose($gz)) {
                throw new \RuntimeException('File arsip tidak bisa ditutup (disk penuh?).');
            }
            $gz = null;

            // Baca ulang hasil kompresinya: file yang terpotong (disk penuh saat flush terakhir,
            // dsb.) tidak boleh dianggap lengkap, karena sesudah ini datanya dihapus.
            $diFile   = $this->hitungFile($tmp);
            $harusnya = array_filter($jumlah);
            ksort($diFile);
            ksort($harusnya);
            if ($diFile !== $harusnya) {
                throw new \RuntimeException('File arsip tidak terbaca utuh sesudah ditulis: ' . json_encode($diFile) . ' vs ' . json_encode($harusnya));
            }
            $lapor('File arsip dibaca ulang: utuh');
        } catch (\Throwable $e) {
            if ($gz) {
                @gzclose($gz);
            }
            @unlink($tmp);
            @unlink($sementara);
            throw $e;
        }

        if (file_exists($path) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("File arsip tidak bisa diberi nama akhir: {$path}");
        }

        return ['path' => $path, 'jumlah' => $jumlah];
    }

    /** Nama tabel bila baris ini satu INSERT dari mysqldump, selain itu null. */
    private function tabelInsert(string $baris): ?string
    {
        return strncmp($baris, 'INSERT', 6) === 0 && preg_match('/^INSERT\s+IGNORE\s+INTO\s+`([^`]+)`/', $baris, $m) ? $m[1] : null;
    }

    /** @return array<string,int> jumlah INSERT per tabel di file .gz (hanya tabel yang ada barisnya) */
    private function hitungFile(string $path): array
    {
        $h = gzopen($path, 'rb');
        if (!$h) {
            throw new \RuntimeException("File arsip tidak bisa dibaca ulang: {$path}");
        }
        $jumlah = [];
        while (($baris = gzgets($h)) !== false) {
            if (($t = $this->tabelInsert($baris)) !== null) {
                $jumlah[$t] = ($jumlah[$t] ?? 0) + 1;
            }
        }
        $utuh = gzeof($h);
        gzclose($h);
        if (!$utuh) {
            throw new \RuntimeException("File arsip rusak (berhenti sebelum akhir): {$path}");
        }

        return $jumlah;
    }

    private function mysqldumpKeFile(string $cmd, string $file): void
    {
        $proc = proc_open($cmd . ' --result-file=' . escapeshellarg($file),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('mysqldump tidak bisa dijalankan.');
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (($kode = proc_close($proc)) !== 0) {
            throw new \RuntimeException("mysqldump gagal (exit {$kode}): " . trim((string) $stderr));
        }
    }

    /**
     * Kanban jadwal yang masuk file, per kelompok jadwal dan per batch, supaya lock dan undo
     * log kecil. Dibatasi id tertinggi saat titik potong: kanban yang lebih baru tidak disentuh.
     */
    private function hapusKanban(array $jadwalIds, array $titik, ArsipLog $log, callable $lapor): void
    {
        $batch = max(500, (int) config('arsip.batch', 5000));
        foreach (['assy_schedule_circuit', 'assy_schedule_shikake'] as $tabel) {
            $maks  = (int) ($titik['maks'][$tabel] ?? 0);
            $total = 0;
            foreach (array_chunk($jadwalIds, 200) as $i => $ids) {
                do {
                    $n = DB::table($tabel)->whereIn('assy_schedule_id', $ids)->where('id', '<=', $maks)->limit($batch)->delete();
                    $total += $n;
                } while ($n >= $batch);
                $log->update(['denyut_at' => now()]);
                if ($i % 20 === 0) {
                    $lapor("Hapus {$tabel}: {$total}");
                }
            }
            $lapor("Hapus {$tabel} selesai: {$total}");
        }
    }

    /**
     * Ledger dan log addition/defect, lalu draft.
     *
     * Ledger dan log dihapus dalam SATU transaksi bersama saldo pembuka cek integritas: kalau
     * arsip terhenti di tengah, tidak ada yang berubah, dan saat dilanjutkan mutasi yang sudah
     * dihapus tidak pernah terhitung dua kali. Hasil cek integritas setiap item sesudahnya
     * harus sama dengan sebelumnya; kalau beda, transaksi dibatalkan.
     */
    private function hapusLog(string $batas, array $kondisi, ArsipLog $log, callable $lapor): void
    {
        $log->update(['denyut_at' => now()]);

        // Id dibaca SEBELUM transaksi, lalu dikunci dan dihapus lewat id. Mengunci atau menghapus
        // lewat kondisi tanggal membuat MariaDB memindai seluruh ledger dan mengunci juga baris
        // bulan berjalan sampai transaksi selesai: verifikasi di semua conveyor menunggu dan bisa
        // gagal (lock wait timeout).
        //
        // Id dipotong paling banyak 2% isi tabel per perintah: kalau lebih, MariaDB memilih memindai
        // tabelnya dan tetap mengunci semuanya.
        $idTabel = [];
        foreach (['kanban_generation_log', ...array_keys(self::TABEL_LOG)] as $tabel) {
            $ids = DB::table($tabel)->whereRaw($kondisi[$tabel])->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
            $idTabel[$tabel] = array_chunk($ids, max(1, min(1000, intdiv(DB::table($tabel)->count(), 50))));
        }

        DB::transaction(function () use ($batas, $kondisi, $idTabel, $log, $lapor) {
            // Dikunci dulu, sebelum bacaan biasa pertama menetapkan snapshot transaksi: baris lama
            // yang sedang ditulis ulang proses lain (mis. verifikasi ulang tanggal lama) selesai
            // dulu, sehingga yang dihitung ke saldo pembuka persis yang dihapus.
            foreach ($idTabel as $tabel => $potongan) {
                foreach ($potongan as $potong) {
                    // Semua kolom dibaca: kalau hanya id, MariaDB memakai index lain dan mengunci
                    // SELURUH tabel, sehingga addition dan defect baru menunggu sampai selesai.
                    DB::table($tabel)->whereIn('id', $potong)->lockForUpdate()->get();
                }
            }

            $sebelum = $this->hasilIntegritas();
            $pembuka = $this->simpanSaldoPembuka($batas, $kondisi, $log);
            $lapor("Saldo pembuka cek integritas: {$pembuka} item");

            foreach ($idTabel as $tabel => $potongan) {
                $total = 0;
                foreach ($potongan as $potong) {
                    $total += DB::table($tabel)->whereIn('id', $potong)->delete();
                }
                $lapor("Hapus {$tabel} selesai: {$total}");
            }

            $sesudah = $this->hasilIntegritas();
            if ($sesudah !== $sebelum) {
                $beda = array_keys(array_diff_assoc($sebelum, $sesudah) + array_diff_assoc($sesudah, $sebelum));
                throw new \RuntimeException('Cek integritas saldo berubah setelah ledger diarsip, langkah ledger dibatalkan: '
                    . implode('; ', array_map(fn ($k) => "{$k}: " . ($sebelum[$k] ?? 0) . ' -> ' . ($sesudah[$k] ?? 0), array_slice($beda, 0, 5)))
                    . (count($beda) > 5 ? ' ... (' . count($beda) . ' item)' : ''));
            }
            $lapor('Cek integritas saldo: sama sebelum dan sesudah');
        });
        $log->update(['denyut_at' => now()]);

        $n = DB::table('generate_draft')->whereRaw($kondisi['generate_draft'])->delete();
        $lapor("Hapus generate_draft selesai: {$n}");
    }

    /**
     * Catatan generate, paling akhir (sesudah ledger dan jadwal): hanya yang masuk file, masih
     * memenuhi syarat, dan sudah tidak dirujuk jadwal maupun ledger mana pun. Jadwal yang
     * ditahan di pindahkanSaldo tetap memegang catatan generatenya sampai arsip berikutnya.
     * DELETE tidak boleh membaca tabelnya sendiri di subquery: id-nya diambil dulu.
     *
     * @param  array<int,int>  $generationIds  catatan generate yang masuk file
     */
    private function hapusGenerate(array $kondisi, array $generationIds, callable $lapor): void
    {
        $boleh = DB::table('kanban_generation')->whereRaw($kondisi['kanban_generation'])->pluck('id')->map(fn ($v) => (int) $v)->all();
        $total = 0;
        foreach (array_chunk(array_values(array_intersect($generationIds, $boleh)), 1000) as $potong) {
            $dipakai = [];
            foreach (['assy_schedule', 'kanban_generation_log'] as $tabel) {
                DB::table($tabel)->whereIn('generation_id', $potong)->distinct()->pluck('generation_id')
                    ->each(function ($id) use (&$dipakai) {
                        $dipakai[(int) $id] = true;
                    });
            }
            $hapus = array_values(array_filter($potong, fn ($id) => !isset($dipakai[$id])));
            if ($hapus) {
                $total += DB::table('kanban_generation')->whereIn('id', $hapus)->delete();
            }
        }
        $lapor("Hapus kanban_generation selesai: {$total}");
    }

    /**
     * Saldo pembuka cek integritas untuk setiap item yang ledger atau log addition/defect-nya
     * akan diarsip: titik awal yang dipakai cek integritas sekarang + Σ delta ledger yang
     * diarsip + addition − defect yang diarsip tetapi dihitung cek integritas (dicatat sesudah
     * titik awal). Waktu dicatat titik awal tetap, sehingga hasil cek integritas sesudah arsip
     * sama persis dengan sebelumnya. Dipanggil SEBELUM ledger dan log dihapus, di transaksi
     * yang sama.
     *
     * @return int jumlah item
     */
    private function simpanSaldoPembuka(string $batas, array $kondisi, ArsipLog $log): int
    {
        $jumlah = 0;
        foreach (['circuit' => 'master_circuit_id', 'shikake' => 'master_shikake_id'] as $tipe => $key) {
            $awal = $this->integritas->titikAwalSql($tipe);
            $add  = "addition_log_{$tipe}";
            $def  = "defect_log_{$tipe}";

            // Subquery berkorelasi per item, bukan derived table ber-GROUP BY yang di-join ke
            // titik awal: rencana LATERAL DERIVED MariaDB untuk bentuk itu bisa memberi hasil
            // salah (lihat BalanceIntegrityService::check). SUM atas nol baris = NULL, jadi NULL
            // berarti item itu tidak punya baris yang diarsip. Kolom tanpa alias di kondisi
            // ledger/log milik tabel subquery-nya sendiri (g / x).
            $rows = $this->integritas->tanpaSplit(fn () => DB::select("
                SELECT a.conveyor_id, a.master_id, a.saldo_awal, a.dicatat_awal, a.tgl_awal,
                       (SELECT SUM(g.delta) FROM kanban_generation_log g FORCE INDEX (idx_generation_group)
                         WHERE g.conveyor_id = a.conveyor_id AND g.item_type = '{$tipe}' AND g.master_id = a.master_id
                           AND ({$kondisi['kanban_generation_log']})) AS d,
                       (SELECT SUM(x.qty_addition) FROM {$add} x
                         WHERE x.conveyor_id = a.conveyor_id AND x.{$key} = a.master_id
                           AND ({$this->awalan($kondisi[$add], 'x')}) AND x.created_at > a.dicatat_awal) AS ad,
                       (SELECT SUM(x.qty_defect) FROM {$def} x
                         WHERE x.conveyor_id = a.conveyor_id AND x.{$key} = a.master_id
                           AND ({$this->awalan($kondisi[$def], 'x')}) AND x.created_at > a.dicatat_awal) AS df
                FROM {$awal} a
                HAVING d IS NOT NULL OR ad IS NOT NULL OR df IS NOT NULL
            "));

            $waktu = now();
            $ragu  = $this->integritas->titikAwalRagu($tipe);
            $baris = array_map(fn ($r) => [
                'item_type'     => $tipe,
                'conveyor_id'   => (int) $r->conveyor_id,
                'master_id'     => (int) $r->master_id,
                'saldo_awal'    => (int) $r->saldo_awal + (int) $r->d + (int) $r->ad - (int) $r->df,
                'dicatat_awal'  => $r->dicatat_awal,
                'tgl_awal'      => $r->tgl_awal,
                'titik_ragu'    => isset($ragu["{$r->conveyor_id}|{$r->master_id}"]),
                'batas_tanggal' => $batas,
                'arsip_log_id'  => $log->id,
                'created_at'    => $waktu,
                'updated_at'    => $waktu,
            ], $rows);

            foreach (array_chunk($baris, 1000) as $potong) {
                DB::table('saldo_pembuka_arsip')->upsert(
                    $potong,
                    ['item_type', 'conveyor_id', 'master_id'],
                    ['saldo_awal', 'dicatat_awal', 'tgl_awal', 'titik_ragu', 'batas_tanggal', 'arsip_log_id', 'updated_at']
                );
            }
            $jumlah += count($baris);
        }

        return $jumlah;
    }

    /**
     * Hasil cek integritas semua item: selisih item yang menyimpang dan jumlah item yang
     * diperiksa, untuk dibandingkan sebelum dan sesudah ledger diarsip.
     *
     * @return array<string,int>
     */
    private function hasilIntegritas(): array
    {
        $hasil = [];
        foreach (['circuit', 'shikake'] as $tipe) {
            $cek = $this->integritas->check($tipe);
            $hasil["{$tipe} diperiksa"] = $cek['diperiksa'];
            foreach ($cek['baris'] as $r) {
                $hasil["{$tipe} conveyor #{$r['conveyor_id']} item #{$r['master_id']}"] = $r['selisih'];
            }
        }
        ksort($hasil);

        return $hasil;
    }

    /** Beri awalan alias pada kolom `id` kondisi log (kondisi lain di tabel itu memakai backtick). */
    private function awalan(string $kondisi, string $alias): string
    {
        return preg_replace('/^\(id \+ 0\) <= /', "({$alias}.id + 0) <= ", $kondisi);
    }

    /**
     * Satu transaksi: saldo pindahan baru, hapus jadwal, listing, dan saldo pindahan lama.
     * Conveyor per CO dikunci (generate/batal menunggu). Yang dihapus = irisan daftar id yang
     * masuk file dengan yang sekarang masih memenuhi syarat, dan saldo setiap conveyor × assy
     * sesudahnya harus sama dengan sebelumnya.
     *
     * @param  array<string, array<int,int>>  $disimpan  daftar id yang masuk file
     */
    private function pindahkanSaldo(string $batas, array $kondisi, array $disimpan, ArsipLog $log, callable $lapor): array
    {
        // Id conveyor dibaca SEBELUM transaksi. Bacaan biasa pertama di dalam transaksi
        // menetapkan snapshot-nya (REPEATABLE READ), dan snapshot itu harus diambil sesudah
        // conveyor terkunci: generate atau batal yang selesai di antaranya tidak terlihat oleh
        // hitungan saldo, sehingga cek saldo gagal tanpa sebab.
        $cvIds = $this->idConveyorPerCo();

        return DB::transaction(function () use ($cvIds, $batas, $kondisi, $disimpan, $log, $lapor) {
            $conveyors = $this->conveyorPerCo($cvIds, true);
            $sekarang  = $this->himpunan($kondisi);
            $ids = [];
            foreach (['jadwal', 'listing', 'pindahan'] as $jenis) {
                $ids[$jenis] = array_values(array_intersect($disimpan[$jenis] ?? [], $sekarang[$jenis]));
            }

            // Jadwal yang mendapat kanban baru sesudah titik potong (mis. verifikasi ulang tanggal
            // lama selama arsip): kanban itu tidak ada di file dan akan ikut terhapus lewat CASCADE.
            $berkanban     = $this->jadwalBerkanban($ids['jadwal']);
            $ids['jadwal'] = array_values(array_diff($ids['jadwal'], $berkanban));

            // Listing dan saldo pindahan yang masih dipakai jadwal yang tidak ikut dihapus (jadwal
            // berkanban di atas, atau jadwal tanggal lama yang dibuat sesudah titik potong) ditahan
            // bersama semua jadwalnya: menghapus listing ikut menghapus jadwal itu lewat CASCADE,
            // dan saldo pindahan yang masih dipakai ditolak FK. Saldo sumber itu tidak berubah;
            // semuanya ikut diarsip bulan berikutnya.
            [$tahanL, $tahanP] = $this->sumberTerpakai($ids);
            if ($tahanL || $tahanP) {
                $ikut = [];
                foreach (array_chunk($ids['jadwal'], 1000) as $potong) {
                    DB::table('assy_schedule')->whereIn('id', $potong)
                        ->where(fn ($q) => $q->whereIn('listing_id', $tahanL ?: [0])->orWhereIn('saldo_pindahan_id', $tahanP ?: [0]))
                        ->pluck('id')->each(function ($id) use (&$ikut) {
                            $ikut[] = (int) $id;
                        });
                }
                $ids['jadwal']   = array_values(array_diff($ids['jadwal'], $ikut));
                $ids['listing']  = array_values(array_diff($ids['listing'], $tahanL));
                $ids['pindahan'] = array_values(array_diff($ids['pindahan'], $tahanP));
                $lapor(sprintf('%d listing dan %d saldo pindahan masih dipakai jadwal yang tidak ikut diarsip (%d jadwal mendapat kanban baru): '
                    . 'ditahan bersama %d jadwalnya sampai arsip berikutnya.', count($tahanL), count($tahanP), count($berkanban), count($ikut)));
            }

            $hitung  = $this->hitungPindahan($conveyors, $ids['listing'], $ids['pindahan']);
            $sebelum = $hitung['saldo'];

            $baris = 0;
            $qty   = 0;
            foreach ($hitung['baru'] as $cvId => $perAssy) {
                foreach ($perAssy as $assy => $p) {
                    if (!is_array($p) || $p['qty'] === 0) {
                        continue;
                    }
                    SaldoPindahan::create([
                        'conveyor_id'   => $cvId,
                        'assy'          => (string) $assy,
                        'batas_tanggal' => $batas,
                        'arsip_log_id'  => $log->id,
                        'qty'           => $p['qty'],
                        'asal'          => $p['asal'],
                    ] + $p['atribut']);
                    $baris++;
                    $qty += $p['qty'];
                }
            }

            // Kanban sudah dihapus per batch; sisa (mis. arsip dilanjutkan) ikut terhapus
            // lewat CASCADE. kanban_balance_*.last_schedule_id menjadi NULL (FK SET NULL).
            $jadwal = 0;
            foreach (array_chunk($ids['jadwal'], 1000) as $potong) {
                $jadwal += DB::table('assy_schedule')->whereIn('id', $potong)->delete();
            }

            // Penanda listing SIREP yang diarsip, sama dengan listing terlindung di sinkron: bila
            // PPC memindahkannya ke tanggal sesudah batas, sinkron menolaknya (tidak memasukkannya
            // lagi sebagai listing baru). Hanya untuk listing yang sudah diproduksi (jadwal
            // terkunci/kanban) atau yang sisanya dibawa ke saldo pindahan. Listing yang belum
            // pernah diproduksi boleh dipindah seperti biasa: tanpa penanda, permintaannya tidak hilang.
            $tahan = array_flip(array_merge($disimpan['listing_tahan'] ?? [], $hitung['sumber']));
            $waktu = now();
            foreach (array_chunk(array_values(array_filter($ids['listing'], fn ($id) => isset($tahan[$id]))), 1000) as $potong) {
                // Qty 0 = sudah dibatalkan atau dipindah PPC (ListingSyncService::nolkan): yang keluar sudah
                // dibawa saldo pindahan, dan bila muncul lagi di tanggal lain permintaannya dihitung penuh.
                $penanda = DB::table('listing_stage')->whereIn('id', $potong)->where('id_listing', '>', 0)->where('qty', '>', 0)
                    ->get(['source', 'id_listing', 'conveyor', 'listing_date_time'])
                    ->map(fn ($r) => [
                        'source'       => (string) $r->source,
                        'id_listing'   => (int) $r->id_listing,
                        'conveyor'     => $r->conveyor,
                        'listing_date' => substr((string) $r->listing_date_time, 0, 10),
                        'arsip_log_id' => $log->id,
                        'created_at'   => $waktu,
                    ])->all();
                DB::table('listing_arsip')->insertOrIgnore($penanda);
            }

            // Listing yang diarsip sudah tidak punya jadwal (sumberTerpakai mengunci rentangnya,
            // jadi jadwal baru untuknya menunggu). Pengaman terakhir: kalau masih ada, batalkan
            // daripada CASCADE menghapus jadwal yang tidak masuk file.
            $listing = 0;
            foreach (array_chunk($ids['listing'], 1000) as $potong) {
                $sisa = DB::table('assy_schedule')->whereIn('listing_id', $potong)->lockForUpdate()->count();
                if ($sisa > 0) {
                    throw new \RuntimeException("{$sisa} jadwal masih memakai listing yang akan diarsip. Dibatalkan; jalankan ulang.");
                }
                $listing += DB::table('listing_stage')->whereIn('id', $potong)->delete();
            }

            // FK RESTRICT menolak bila saldo pindahan lama masih dipakai jadwal.
            $pindahanLama = 0;
            foreach (array_chunk($ids['pindahan'], 1000) as $potong) {
                $pindahanLama += DB::table('saldo_pindahan')->whereIn('id', $potong)->delete();
            }

            $sesudah = [];
            foreach ($conveyors as $cv) {
                $sesudah[$cv->id] = $this->saldoBersih($cv);
            }

            $beda = [];
            foreach ($sebelum + $sesudah as $cvId => $_) {
                $a = $sebelum[$cvId] ?? [];
                $b = $sesudah[$cvId] ?? [];
                foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $assy) {
                    if (($a[$assy] ?? 0) !== ($b[$assy] ?? 0)) {
                        $beda[] = "conveyor #{$cvId} {$assy}: " . ($a[$assy] ?? 0) . ' -> ' . ($b[$assy] ?? 0);
                    }
                }
            }
            if ($beda) {
                throw new \RuntimeException('Saldo berubah setelah arsip, semua langkah saldo dibatalkan: '
                    . implode('; ', array_slice($beda, 0, 5)) . (count($beda) > 5 ? ' ...' : ''));
            }

            $lapor("Saldo pindahan: {$baris} baris, {$qty} pcs; jadwal {$jadwal}, listing {$listing}, pindahan lama {$pindahanLama}. Saldo sama.");

            return [
                'conveyor_per_co'  => $conveyors->count(),
                'pindahan_baru'    => $baris,
                'qty_pindahan'     => $qty,
                'pindahan_dihapus' => $pindahanLama,
                'jadwal_dihapus'   => $jadwal,
                'listing_dihapus'  => $listing,
                'jadwal_ditahan'   => count($disimpan['jadwal'] ?? []) - count($ids['jadwal']),
                'listing_ditahan'  => count($disimpan['listing'] ?? []) - count($ids['listing']),
                'cek_saldo'        => 'sama',
                'assy_dicek'       => array_sum(array_map('count', $sebelum)),
            ];
        });
    }

    /**
     * Listing yang punya jadwal terkunci atau kanban (sama dengan ListingSyncService::isProtected).
     *
     * @param  array<int,int>  $listingIds
     * @return array<int,int> urut naik
     */
    private function listingTerlindung(array $listingIds): array
    {
        $hasil = [];
        foreach (array_chunk($listingIds, 1000) as $potong) {
            DB::table('assy_schedule as s')
                ->whereIn('s.listing_id', $potong)
                ->where(fn ($q) => $q->where('s.is_lock', '!=', 0)
                    ->orWhereExists(fn ($k) => $k->select(DB::raw(1))->from('assy_schedule_circuit as c')->whereColumn('c.assy_schedule_id', 's.id'))
                    ->orWhereExists(fn ($k) => $k->select(DB::raw(1))->from('assy_schedule_shikake as k')->whereColumn('k.assy_schedule_id', 's.id')))
                ->distinct()
                ->pluck('s.listing_id')
                ->each(function ($id) use (&$hasil) {
                    $hasil[] = (int) $id;
                });
        }
        sort($hasil);

        return $hasil;
    }

    /**
     * Jadwal (dari daftar) yang masih punya kanban, dibaca dengan kunci. Kanban sampai id
     * tertinggi saat titik potong sudah dihapus lebih dulu, jadi yang tersisa adalah kanban
     * yang dibuat sesudahnya (mis. verifikasi ulang tanggal lama selama arsip) dan tidak ada
     * di file.
     *
     * @return array<int,int>
     */
    private function jadwalBerkanban(array $jadwalIds): array
    {
        $hasil = [];
        foreach (array_chunk($jadwalIds, 1000) as $potong) {
            foreach (['assy_schedule_circuit', 'assy_schedule_shikake'] as $tabel) {
                DB::table($tabel)->whereIn('assy_schedule_id', $potong)->lockForUpdate()->pluck('assy_schedule_id')
                    ->each(function ($id) use (&$hasil) {
                        $hasil[(int) $id] = true;
                    });
            }
        }

        return array_keys($hasil);
    }

    /**
     * Listing dan saldo pindahan (dari daftar hapus) yang masih dipakai jadwal di luar daftar
     * hapus. Dibaca dengan kunci (FOR UPDATE, data terbaru, bukan snapshot transaksi): jadwal
     * yang dibuat proses lain sesudah titik potong ikut terlihat, dan jadwal baru untuk sumber
     * ini menunggu sampai transaksi selesai.
     *
     * @param  array{jadwal: array<int,int>, listing: array<int,int>, pindahan: array<int,int>}  $ids
     * @return array{0: array<int,int>, 1: array<int,int>}  [listing, saldo pindahan]
     */
    private function sumberTerpakai(array $ids): array
    {
        $hapus = array_flip($ids['jadwal']);
        $hasil = ['listing_id' => [], 'saldo_pindahan_id' => []];
        foreach (['listing_id' => $ids['listing'], 'saldo_pindahan_id' => $ids['pindahan']] as $kolom => $sumber) {
            foreach (array_chunk($sumber, 1000) as $potong) {
                foreach (DB::table('assy_schedule')->whereIn($kolom, $potong)->lockForUpdate()->get(['id', $kolom]) as $j) {
                    if (!isset($hapus[(int) $j->id])) {
                        $hasil[$kolom][(int) $j->{$kolom}] = true;
                    }
                }
            }
        }

        return [array_keys($hasil['listing_id']), array_keys($hasil['saldo_pindahan_id'])];
    }

    /** @return array<string, array<int,int>> id per himpunan, urut naik */
    private function himpunan(array $kondisi): array
    {
        $hasil = [];
        foreach (self::HIMPUNAN as $jenis => $tabel) {
            $hasil[$jenis] = DB::table($tabel)->whereRaw($kondisi[$tabel])->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        }

        return $hasil;
    }

    /**
     * Saldo sekarang per conveyor × assy dan saldo pindahan baru dari sumber yang diarsip.
     * Sumber yang diarsip hanya dipakai jadwal yang ikut diarsip, sehingga sisanya (masuk −
     * keluar menurut SaldoService) persis yang hilang dari saldo saat sumber dan jadwalnya
     * dihapus.
     *
     * @return array{saldo: array<int, array<string,int>>, baru: array<int, array<string, mixed>>, sumber: array<int,int>}
     *         sumber = id listing yang diarsip dan ikut dihitung saldo pindahan
     */
    private function hitungPindahan($conveyors, array $listingIds, array $pindahanIds): array
    {
        $la = array_flip($listingIds);
        $pa = array_flip($pindahanIds);
        $saldo  = [];
        $baru   = [];
        $sumberListing = [];

        foreach ($conveyors as $cv) {
            $sumber = $this->saldo->listings($cv);
            $saldo[$cv->id] = $this->bersih($this->saldo->perAssy($sumber));

            foreach ($sumber as $s) {
                $diarsip = $s->pindahan_id ? isset($pa[$s->pindahan_id]) : isset($la[$s->id]);
                if (!$diarsip) {
                    continue;
                }
                $baru[$cv->id]['_conveyor'] ??= $cv->conveyor;
                $p = $baru[$cv->id][$s->assy] ?? [
                    'qty'     => 0,
                    'atribut' => [],
                    'asal'    => ['listing' => 0, 'pindahan' => 0, 'masuk' => 0, 'keluar' => 0, 'dari' => null, 'sampai' => null],
                ];
                $p['qty'] += $s->sisa;
                // Sumber urut FIFO: yang terakhir = paling baru, atributnya dipakai generate.
                $p['atribut'] = [
                    'assycode' => $s->assycode,
                    'carline'  => $s->carline ?? null,
                    'seq'      => (int) $s->seq,
                    'plt'      => (int) $s->plt,
                    'mode'     => (int) $s->mode,
                    'snp'      => (int) $s->snp,
                    'snpa'     => (int) $s->snpa,
                ];
                $p['asal'][$s->pindahan_id ? 'pindahan' : 'listing']++;
                $p['asal']['masuk']  += $s->qty;
                $p['asal']['keluar'] += $s->keluar;
                $p['asal']['dari']   ??= $s->date;
                $p['asal']['sampai'] = $s->date;
                $baru[$cv->id][$s->assy] = $p;
                if (!$s->pindahan_id) {
                    $sumberListing[] = (int) $s->id;
                }
            }
        }

        return ['saldo' => $saldo, 'baru' => $baru, 'sumber' => $sumberListing];
    }

    private function saldoBersih(MasterConveyor $cv): array
    {
        return $this->bersih($this->saldo->perAssy($this->saldo->listings($cv)));
    }

    /** Buang assy bersaldo 0 dan urutkan, supaya sebelum/sesudah bisa dibandingkan. */
    private function bersih(array $perAssy): array
    {
        $perAssy = array_filter($perAssy, fn ($q) => (int) $q !== 0);
        ksort($perAssy);

        return array_map('intval', $perAssy);
    }

    /** @return array<int,int> id conveyor per CO (tanpa kunci) */
    private function idConveyorPerCo(): array
    {
        return MasterConveyor::withoutGlobalScope('restrictedByArea')
            ->where('generate_mode', MasterConveyor::MODE_PER_CO)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * Conveyor per CO dari daftar id. Dengan $kunci, barisnya dikunci lewat id (PRIMARY KEY):
     * FOR UPDATE pada generate_mode (tanpa index) akan memindai dan mengunci SEMUA conveyor,
     * sehingga addition, defect, dan sinkron di conveyor lain ikut menunggu.
     *
     * @param  array<int,int>  $ids  dari idConveyorPerCo()
     */
    private function conveyorPerCo(array $ids, bool $kunci)
    {
        return MasterConveyor::withoutGlobalScope('restrictedByArea')
            ->whereIn('id', $ids ?: [0])
            ->orderBy('id')
            ->when($kunci, fn ($q) => $q->lockForUpdate())
            ->get()
            ->filter(fn (MasterConveyor $cv) => $cv->generate_mode === MasterConveyor::MODE_PER_CO)
            ->values();
    }

    /**
     * Statistik index tabel yang barisnya banyak dihapus dihitung ulang (cepat: InnoDB hanya
     * membaca contoh halaman). Dengan perkiraan lama MariaDB bisa memilih index yang jauh
     * lebih lambat sampai statistiknya diperbarui sendiri (diukur: cek integritas 20 detik
     * dengan statistik lama, 2,4 detik sesudah ANALYZE). Gagal di sini tidak menggagalkan arsip.
     */
    private function perbaruiStatistik(callable $lapor): void
    {
        $mulai = microtime(true);
        try {
            DB::select('ANALYZE TABLE ' . implode(', ', array_map(fn ($t) => "`{$t}`", self::TABEL)));
            $lapor(sprintf('Statistik tabel diperbarui (%.1f dtk).', microtime(true) - $mulai));
        } catch (\Throwable $e) {
            Log::warning('Arsip: ANALYZE TABLE gagal', ['error' => $e->getMessage()]);
            $lapor('Statistik tabel tidak diperbarui: ' . $e->getMessage());
        }
    }

    /** Kecilkan file tabel sesudah arsip (bisa beberapa menit; di luar jam kerja). */
    private function optimize(callable $lapor): void
    {
        foreach (['assy_schedule_circuit', 'assy_schedule_shikake', 'kanban_generation_log', 'assy_schedule', 'listing_stage'] as $tabel) {
            $mulai = microtime(true);
            DB::select("OPTIMIZE TABLE `{$tabel}`");
            $lapor(sprintf('OPTIMIZE %s: %.0f dtk', $tabel, microtime(true) - $mulai));
        }
    }
}
