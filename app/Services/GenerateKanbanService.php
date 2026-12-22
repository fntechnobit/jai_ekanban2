<?php

namespace App\Services;

use App\Models\ArsipLog;
use App\Models\AssySchedule;
use App\Models\AssyScheduleCircuit;
use App\Models\AssyScheduleShikake;
use App\Models\GenerateDraft;
use App\Models\KanbanBalanceCircuit;
use App\Models\KanbanBalanceShikake;
use App\Models\KanbanGeneration;
use App\Models\KanbanGenerationLog;
use App\Models\MasterConveyor;
use App\Models\User;
use App\Services\Schedule\AssyMasterChecker;
use App\Services\Schedule\CoSequence;
use App\Services\Schedule\ScheduleCleanupService;
use App\Support\PrintBerjalan;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Generate Kanban per CO: generate, batal, dan pindah mode conveyor.
 *
 * Satu generate = satu CV, satu CO rakit, qty per assy. Di dalam satu transaksi:
 * kunci conveyor, hitung ulang saldo, tolak bila qty melebihi saldo, tulis baris
 * assy_schedule terkunci per baris listing (FIFO), lalu buat kanbannya. Melebihi
 * kapasitas CO boleh, dicatat sebagai peringatan. Halaman Print, History, Defect,
 * dan Addition membaca hasilnya tanpa diubah karena barisnya sudah terkunci.
 *
 * Generate dan Batal hanya untuk Super Admin dan Admin (User::isAdmin), dicek di sini,
 * bukan hanya di layar.
 */
class GenerateKanbanService
{
    public function __construct(
        private readonly SaldoService $saldo,
        private readonly CoSequence $sequence,
        private readonly KanbanGeneratorService $generator,
        private readonly ScheduleCleanupService $cleanup,
        private readonly AssyMasterChecker $masterChecker,
    ) {
    }

    /**
     * @param  array<string, int>  $items  assy => qty
     * @param  string  $token     token permintaan dari halaman; klik ganda dengan token
     *                            yang sama tidak membuat generate kedua
     * @param  bool    $allowPast hanya untuk uji pada data lama: izinkan CO yang jam
     *                            rakitnya sudah lewat
     * @param  int|null $genTerakhir id generate terakhir conveyor ini menurut layar (0 = belum
     *                            ada). Berbeda berarti PC lain sudah generate atau membatalkan
     *                            sejak layar dimuat, dan isi CO di layar sudah tidak berlaku
     */
    public function generate(
        int $conveyorId,
        string $date,
        int $shift,
        int $cutoff,
        array $items,
        string $token,
        User $user,
        bool $allowPast = false,
        ?int $genTerakhir = null
    ): array {
        if (!$user->isAdmin()) {
            return $this->gagal('Generate hanya untuk Super Admin dan Admin.');
        }

        if (!in_array($shift, [1, 2], true) || $cutoff < 1 || $cutoff > 5) {
            return $this->gagal('Shift atau CO tidak dikenal.');
        }

        $token = trim($token);
        if ($token === '' || strlen($token) > 64) {
            return $this->gagal('Token permintaan tidak sah. Muat ulang halaman lalu ulangi.');
        }

        $date = Carbon::parse($date)->format('Y-m-d');
        $isi  = [];
        foreach ($items as $assy => $qty) {
            $assy = trim((string) $assy);
            $qty  = (int) $qty;
            if ($assy !== '' && $qty > 0) {
                $isi[$assy] = ($isi[$assy] ?? 0) + $qty;
            }
        }

        if ($isi === []) {
            return $this->gagal('Tidak ada qty yang di-generate.');
        }

        if (!$allowPast && CoSequence::endsAt($date, $shift, $cutoff)->lte(now())) {
            return $this->gagal(sprintf(
                'Jam rakit S%d CO%d %s sudah lewat. Isi assy ini ke CO berikutnya.',
                $shift, $cutoff, Carbon::parse($date)->format('d-m-Y')
            ));
        }

        try {
            return DB::transaction(function () use ($conveyorId, $date, $shift, $cutoff, $isi, $token, $user, $genTerakhir) {
                // Generate, batal, dan pindah mode conveyor ini saling menunggu.
                $conveyor = MasterConveyor::withoutGlobalScope('restrictedByArea')
                    ->whereKey($conveyorId)
                    ->lockForUpdate()
                    ->first();

                if (!$conveyor) {
                    return $this->gagal('Conveyor tidak ditemukan.');
                }

                if ($tolak = $this->tolakSaatArsip()) {
                    return $tolak;
                }

                $sudah = KanbanGeneration::where('request_token', $token)->first();
                if ($sudah) {
                    return $this->hasil($sudah, true);
                }

                if (!$conveyor->isPerCo()) {
                    return $this->gagal("{$conveyor->conveyor} masih memakai Schedule Verification.");
                }

                $kini = (int) KanbanGeneration::where('conveyor_id', $conveyor->id)->max('id');
                if ($genTerakhir !== null && $kini !== $genTerakhir) {
                    return $this->gagal("Isi {$conveyor->conveyor} berubah sejak halaman ini dimuat: ada generate atau pembatalan dari "
                        . 'layar lain. Tidak ada yang di-generate; periksa isi terbaru lalu ulangi.', 'usang');
                }

                $listings = $this->saldo->listings($conveyor);
                $urutan   = $this->sequence->build(
                    $this->saldo->days($listings),
                    (int) $conveyor->capacity,
                    $conveyor->overtime_capacity,
                    (int) ($conveyor->shift_start ?? 1)
                );

                $key  = CoSequence::key($date, $shift, $cutoff);
                $slot = CoSequence::find($urutan, $key);

                if (!$slot) {
                    return $this->gagal(sprintf(
                        'S%d CO%d %s tidak ada di urutan CO %s: tidak ada listing pada tanggal itu, '
                        . 'shift itu tidak jalan, atau hari itu tidak lembur.',
                        $shift, $cutoff, Carbon::parse($date)->format('d-m-Y'), $conveyor->conveyor
                    ));
                }

                // Saldo dihitung ulang di dalam kunci: generate lain yang baru selesai ikut terhitung.
                $saldoAssy = $this->saldo->perAssy($listings);
                $drafts    = $this->saldo->drafts($conveyor->id);
                $kurang    = [];

                foreach ($isi as $assy => $qty) {
                    $boleh = $this->saldo->available($saldoAssy, $drafts, $key, $assy);
                    if ($qty > $boleh) {
                        $kurang[] = sprintf('%s %d pcs, saldo yang bisa dipakai %d', $assy, $qty, max(0, $boleh));
                    }
                }

                if ($kurang !== []) {
                    return $this->gagal('Qty melebihi saldo: ' . implode('; ', $kurang)
                        . '. Generate tidak boleh melebihi saldo SIREP.', 'saldo');
                }

                $peringatan = $this->peringatanKapasitas($conveyor, $slot, array_sum($isi));

                // Saldonya tetap keluar, tetapi tidak ada kanban yang terbit.
                if ($tanpaMaster = $this->masterChecker->missing($conveyor->id, array_keys($isi))) {
                    $peringatan[] = 'Assy tanpa master circuit/shikake di conveyor ini, jadi TIDAK ada kanbannya: '
                        . implode(', ', $tanpaMaster) . '. Batalkan generate ini, lengkapi masternya, lalu generate lagi.';
                }
                $print      = CoSequence::printSlot($urutan, $key);

                $generation = KanbanGeneration::create([
                    'conveyor_id'   => $conveyor->id,
                    'schedule_date' => $date,
                    'shift'         => $shift,
                    'cutoff'        => $cutoff,
                    'print_date'    => $print['date'] ?? null,
                    'print_shift'   => $print['shift'] ?? null,
                    'print_cutoff'  => $print['cutoff'] ?? null,
                    'qty_total'     => array_sum($isi),
                    'warnings'      => $peringatan ?: null,
                    'request_token' => $token,
                    'created_by'    => $user->id,
                ]);

                // Hari lembur = urutan hari itu punya CO5 (SIREP lembur atau qty melebihi kapasitas normal).
                $lembur = CoSequence::find($urutan, CoSequence::key($date, $shift, 5)) !== null;
                $waktu  = now();

                foreach ($isi as $assy => $qty) {
                    foreach ($this->saldo->takeFifo($listings, $assy, $qty) as $ambil) {
                        $l = $ambil['listing'];
                        AssySchedule::create([
                            'schedule'             => $date,
                            'conveyor_id'          => $conveyor->id,
                            // Sumber saldo pindahan (sisa listing yang sudah diarsip) tidak
                            // punya listing; keluarnya dicatat lewat saldo_pindahan_id.
                            'listing_id'           => $l->pindahan_id ? null : $l->id,
                            'saldo_pindahan_id'    => $l->pindahan_id,
                            'shift'                => $shift,
                            'cutoff'               => $cutoff,
                            'generation_id'        => $generation->id,
                            'assycode'             => $l->assycode,
                            'assy'                 => $assy,
                            'qty'                  => $ambil['qty'],
                            'seq'                  => $l->seq,
                            'plt'                  => $l->plt,
                            'mode'                 => $l->mode,
                            'snp'                  => $l->snp,
                            'snpa'                 => $l->snpa,
                            'is_lock'              => 1,
                            'verified_at'          => $waktu,
                            'verified_by'          => $user->id,
                            'verified_capacity'    => $conveyor->capacity,
                            'verified_is_overtime' => $lembur,
                            'created_by'           => $user->id,
                        ]);
                    }
                }

                $jumlah = $this->generator->generateForGeneration($generation);
                $generation->update($jumlah);

                // Isian manual CO ini sudah terpakai.
                GenerateDraft::where('conveyor_id', $conveyor->id)
                    ->whereDate('schedule_date', $date)
                    ->where('shift', $shift)
                    ->where('cutoff', $cutoff)
                    ->delete();

                Log::info('Generate kanban per CO', [
                    'generation_id' => $generation->id,
                    'conveyor'      => $conveyor->conveyor,
                    'slot'          => $key,
                    'qty'           => $isi,
                    'circuit'       => $jumlah['circuit_count'],
                    'shikake'       => $jumlah['shikake_count'],
                    'warnings'      => $peringatan,
                    'user_id'       => $user->id,
                ]);

                return $this->hasil($generation->fresh(), false);
            });
        } catch (\Throwable $e) {
            Log::error('Generate kanban per CO gagal', [
                'conveyor_id' => $conveyorId,
                'slot'        => CoSequence::key($date, $shift, $cutoff),
                'error'       => $e->getMessage(),
            ]);

            return $this->gagal('Generate gagal, tidak ada yang tersimpan: ' . $e->getMessage());
        }
    }

    /**
     * Simpan isian manual satu CO: qty per assy untuk seluruh isi CO itu (yang belum
     * di-generate). Isian lama CO itu diganti. qty 0 = assy itu sengaja dikosongkan.
     * Qty yang melebihi saldo yang bisa dipakai dipangkas ke saldo itu dan dilaporkan;
     * melebihi kapasitas boleh. $items kosong = kembali memakai saran pembagian.
     *
     * @param  array<string, int>  $items  assy => qty
     */
    public function saveDraft(int $conveyorId, string $date, int $shift, int $cutoff, array $items, User $user): array
    {
        if (!$user->isAdmin()) {
            return $this->gagal('Mengubah isian hanya untuk Super Admin dan Admin.');
        }

        if (!in_array($shift, [1, 2], true) || $cutoff < 1 || $cutoff > 5) {
            return $this->gagal('Shift atau CO tidak dikenal.');
        }

        $date = Carbon::parse($date)->format('Y-m-d');

        if (CoSequence::endsAt($date, $shift, $cutoff)->lte(now())) {
            return $this->gagal(sprintf(
                'Jam rakit S%d CO%d %s sudah lewat, isiannya tidak bisa diubah lagi.',
                $shift, $cutoff, Carbon::parse($date)->format('d-m-Y')
            ));
        }

        $isi = [];
        foreach ($items as $assy => $qty) {
            $assy = trim((string) $assy);
            if ($assy !== '') {
                $isi[$assy] = max(0, (int) $qty);
            }
        }

        return DB::transaction(function () use ($conveyorId, $date, $shift, $cutoff, $isi, $user) {
            $conveyor = MasterConveyor::withoutGlobalScope('restrictedByArea')
                ->whereKey($conveyorId)
                ->lockForUpdate()
                ->first();

            if (!$conveyor) {
                return $this->gagal('Conveyor tidak ditemukan.');
            }

            if ($tolak = $this->tolakSaatArsip()) {
                return $tolak;
            }

            if (!$conveyor->isPerCo()) {
                return $this->gagal("{$conveyor->conveyor} masih memakai Schedule Verification.");
            }

            $hapus = fn () => GenerateDraft::where('conveyor_id', $conveyor->id)
                ->whereDate('schedule_date', $date)
                ->where('shift', $shift)
                ->where('cutoff', $cutoff)
                ->delete();

            $label = sprintf('%s S%d CO%d %s', $conveyor->conveyor, $shift, $cutoff, Carbon::parse($date)->format('d-m-Y'));

            if ($isi === []) {
                $hapus();

                return ['success' => true, 'message' => "{$label} kembali memakai saran pembagian.", 'clamped' => []];
            }

            $listings = $this->saldo->listings($conveyor);
            $urutan   = $this->sequence->build(
                $this->saldo->days($listings),
                (int) $conveyor->capacity,
                $conveyor->overtime_capacity,
                (int) ($conveyor->shift_start ?? 1)
            );
            $key = CoSequence::key($date, $shift, $cutoff);

            if (!CoSequence::find($urutan, $key)) {
                return $this->gagal("{$label} tidak ada di urutan CO conveyor ini.");
            }

            $dikenal = $listings->pluck('assy')->unique()->flip();
            $asing   = array_values(array_filter(array_keys($isi), fn ($a) => !isset($dikenal[$a])));
            if ($asing !== []) {
                return $this->gagal('Assy ' . implode(', ', $asing) . " tidak ada di listing {$conveyor->conveyor}.");
            }

            $saldoAssy = $this->saldo->perAssy($listings);
            $drafts    = $this->saldo->drafts($conveyor->id);
            $dipangkas = [];

            foreach ($isi as $assy => $qty) {
                $boleh = max(0, $this->saldo->available($saldoAssy, $drafts, $key, $assy));
                if ($qty > $boleh) {
                    $dipangkas[$assy] = $boleh;
                    $isi[$assy] = $boleh;
                }
            }

            $hapus();
            foreach ($isi as $assy => $qty) {
                GenerateDraft::create([
                    'conveyor_id'   => $conveyor->id,
                    'schedule_date' => $date,
                    'shift'         => $shift,
                    'cutoff'        => $cutoff,
                    'assy'          => $assy,
                    'qty'           => $qty,
                    'updated_by'    => $user->id,
                ]);
            }

            $pesan = "{$label} disimpan.";
            if ($dipangkas !== []) {
                $pesan .= ' Melebihi saldo, diisi sebesar saldo yang bisa dipakai: '
                    . implode(', ', array_map(fn ($a, $q) => "{$a} {$q} pcs", array_keys($dipangkas), $dipangkas))
                    . '. Melebihi kapasitas boleh, melebihi saldo tidak.';
            }

            return ['success' => true, 'message' => $pesan, 'clamped' => $dipangkas];
        });
    }

    /**
     * Batalkan generate terakhir satu conveyor. Hanya bila belum ada kanbannya yang
     * diprint; yang sudah diprint dikoreksi lewat Defect atau Addition, juga oleh admin.
     *
     * Sisa lot dibalik dari delta ledger. Nomor urut terakhir tidak dimundurkan supaya
     * barcode tidak pernah kembar.
     */
    public function cancel(int $conveyorId, int $generationId, User $user): array
    {
        if (!$user->isAdmin()) {
            return $this->gagal('Batal generate hanya untuk Super Admin dan Admin.');
        }

        try {
            return DB::transaction(function () use ($conveyorId, $generationId, $user) {
                $conveyor = MasterConveyor::withoutGlobalScope('restrictedByArea')
                    ->whereKey($conveyorId)
                    ->lockForUpdate()
                    ->first();

                $generation = $conveyor
                    ? KanbanGeneration::where('conveyor_id', $conveyor->id)->find($generationId)
                    : null;

                if (!$generation) {
                    return $this->gagal('Generate tidak ditemukan; mungkin sudah dibatalkan.');
                }

                if ($tolak = $this->tolakSaatArsip()) {
                    return $tolak;
                }

                // Generate sebelum batas arsip sebagian datanya (kanban atau ledger) sudah
                // dipindah ke file arsip: membatalkannya akan membalik sisa lot dengan data yang
                // tidak lengkap.
                $batasArsip = ArsipLog::batasBerlaku();
                if ($batasArsip && $generation->schedule_date->format('Y-m-d') < $batasArsip) {
                    return $this->gagal('Generate ini sebelum batas arsip ' . Carbon::parse($batasArsip)->format('d-m-Y')
                        . ' dan datanya sudah diarsip; tidak bisa dibatalkan. Koreksi lewat Defect atau Addition.');
                }

                $terakhir = (int) KanbanGeneration::where('conveyor_id', $conveyor->id)->max('id');
                if ($generation->id !== $terakhir) {
                    return $this->gagal("Hanya generate terakhir {$conveyor->conveyor} yang bisa dibatalkan.");
                }

                $jadwal = AssySchedule::where('generation_id', $generation->id)->pluck('id')->all();

                $tercetak = $this->hitungKanban($jadwal, fn ($q) => $q->where(fn ($w) => $w->where('is_printed', true)->orWhere('print_count', '>', 0)));
                if ($tercetak > 0) {
                    return $this->gagal("{$tercetak} kanban dari generate ini sudah diprint, jadi generate ini tidak bisa "
                        . 'dibatalkan. Koreksi lewat Defect atau Addition.', 'printed');
                }

                // Tiket yang sedang dicetak belum berstatus printed (lihat PrintBerjalan).
                $sedangDicetak = fn (string $sejak) => "Kanban dari generate ini sedang dicetak di salah satu PC (mulai {$sejak}), jadi "
                    . 'belum bisa dibatalkan. Bila ternyata tidak ada yang mencetak, coba lagi ' . PrintBerjalan::MENIT . ' menit sesudah jam itu.';
                if ($sejak = PrintBerjalan::sejak($jadwal)) {
                    return $this->gagal($sedangDicetak($sejak), 'printed');
                }

                // Kanban lain yang menempel di jadwal ini (mestinya tidak ada) tidak boleh ikut terhapus.
                $asing = $this->hitungKanban($jadwal, fn ($q) => $q->where(fn ($w) => $w->whereNull('generation_id')->orWhere('generation_id', '!=', $generation->id)));
                if ($asing > 0) {
                    return $this->gagal('Jadwal generate ini memegang kanban lain, jadi tidak dibatalkan. Hubungi admin sistem.');
                }

                foreach (KanbanGenerationLog::where('generation_id', $generation->id)->get() as $row) {
                    $balance = $row->item_type === KanbanGenerationLog::TYPE_CIRCUIT
                        ? KanbanBalanceCircuit::kunci($conveyor->id, (int) $row->master_id)
                        : KanbanBalanceShikake::kunci($conveyor->id, (int) $row->master_id);

                    if (!$balance) {
                        continue;
                    }

                    // Bisa minus bila sisa lot generate ini sudah terpakai mutasi lain (mis. defect):
                    // kekurangannya ditutup generate berikutnya (lihat reverseBalanceForScheduleGroup).
                    $balance->sisa = (int) $balance->sisa - (int) $row->delta;
                    $balance->save();
                }

                $kanbanCircuit = $jadwal ? AssyScheduleCircuit::whereIn('assy_schedule_id', $jadwal)->delete() : 0;
                $kanbanShikake = $jadwal ? AssyScheduleShikake::whereIn('assy_schedule_id', $jadwal)->delete() : 0;
                KanbanGenerationLog::where('generation_id', $generation->id)->delete();
                AssySchedule::where('generation_id', $generation->id)->delete();
                $generation->delete();

                // Diperiksa sekali lagi: izin cetak bisa diberikan selama penghapusan di atas. Dilempar
                // sebagai exception supaya penghapusannya dibatalkan.
                if ($sejak = PrintBerjalan::sejak($jadwal, true)) {
                    throw new \RuntimeException($sedangDicetak($sejak));
                }

                Log::info('Batal generate kanban per CO', [
                    'generation_id' => $generation->id,
                    'conveyor'      => $conveyor->conveyor,
                    'slot'          => CoSequence::key($generation->schedule_date->format('Y-m-d'), $generation->shift, $generation->cutoff),
                    'circuit'       => $kanbanCircuit,
                    'shikake'       => $kanbanShikake,
                    'user_id'       => $user->id,
                ]);

                return [
                    'success' => true,
                    'message' => sprintf(
                        'Generate %s S%d CO%d %s dibatalkan: %d kanban circuit dan %d kanban shikake dihapus, qty kembali ke saldo.',
                        $conveyor->conveyor, $generation->shift, $generation->cutoff,
                        $generation->schedule_date->format('d-m-Y'), $kanbanCircuit, $kanbanShikake
                    ),
                ];
            });
        } catch (\Throwable $e) {
            Log::error('Batal generate kanban per CO gagal', ['generation_id' => $generationId, 'error' => $e->getMessage()]);

            return $this->gagal('Batal gagal, tidak ada yang berubah: ' . $e->getMessage());
        }
    }

    /**
     * Alasan mode conveyor belum boleh dipindah: shift atau sisa listing yang sesudah pindah tidak
     * bisa diproses jalur mana pun. Mode berlaku seketika, $since hanya awal hitungan saldo.
     *
     * @return array<int, string>  kosong = boleh
     */
    public function halanganPindahMode(MasterConveyor $conveyor, string $mode, Carbon $since): array
    {
        if ($conveyor->generate_mode === $mode) {
            return ["{$conveyor->conveyor} sudah memakai mode {$mode}"
                . ($conveyor->generate_mode_since ? ' sejak ' . Carbon::parse($conveyor->generate_mode_since)->format('d-m-Y H:i') : '') . '. '
                . ($mode === MasterConveyor::MODE_PER_CO ? 'Mengulang perintah ini dengan tanggal lain akan membuang saldo sebelum tanggal itu, jadi ditolak.' : 'Tidak ada yang diubah.')];
        }

        $nama    = fn (string $tgl, int $shift) => "S{$shift} " . Carbon::parse($tgl)->format('d-m-Y');
        $belumLewat = fn (string $tgl, int $shift) => CoSequence::endsAt($tgl, $shift, 5)->gt(now());
        $perShift = fn ($query) => $query->where('conveyor_id', $conveyor->id)
            ->where('schedule', '>=', now()->subDay()->format('Y-m-d'))
            ->groupByRaw('DATE(schedule), shift')
            ->selectRaw('DATE(schedule) AS tgl, shift, SUM(qty) AS qty')
            ->orderByRaw('DATE(schedule), shift')
            ->toBase()->get()
            ->filter(fn ($r) => $belumLewat($r->tgl, (int) $r->shift));

        if ($mode === MasterConveyor::MODE_PER_CO) {
            // Shift sebelum $since yang belum diverifikasi: verifikasi menolak conveyor per CO, dan
            // listing-nya sebelum awal saldo.
            $pending = $perShift(AssySchedule::where('is_lock', 0)->whereNull('generation_id'))
                ->filter(fn ($r) => CoSequence::startsAt($r->tgl, (int) $r->shift, 1)->lt($since));

            return $pending->map(fn ($r) => $nama($r->tgl, (int) $r->shift) . " ({$r->qty} pcs) belum diverifikasi. Verifikasi dulu, lalu ulangi perintah ini.")->values()->all();
        }

        // Kembali ke verifikasi: hari yang sudah berisi generate per CO tidak bisa diverifikasi lagi,
        // jadi sisa listing sampai hari itu harus dihabiskan (atau generate-nya dibatalkan) dulu.
        $berisi = $perShift(AssySchedule::whereNotNull('generation_id'));
        if ($berisi->isEmpty()) {
            return [];
        }

        $sampai = $berisi->max('tgl');
        $sisa   = $this->saldo->listings($conveyor)->filter(fn ($l) => $l->date <= $sampai)->groupBy('assy')->map(fn ($g) => $g->sum('sisa'))->filter(fn ($q) => $q > 0);

        return $sisa->isEmpty() ? [] : [
            $berisi->map(fn ($r) => $nama($r->tgl, (int) $r->shift))->implode(', ') . ' sudah berisi generate per CO sehingga tidak bisa diverifikasi, padahal masih ada '
            . $sisa->sum() . ' pcs listing sampai ' . Carbon::parse($sampai)->format('d-m-Y') . ' yang belum di-generate (' . $sisa->map(fn ($q, $a) => "{$a} {$q}")->implode(', ') . '). '
            . 'Generate dulu sisanya, atau batalkan generate yang belum diprint, lalu ulangi perintah ini.',
        ];
    }

    /**
     * Pindahkan conveyor ke generate per CO atau kembali ke verifikasi.
     *
     * Ke per_co: jadwal rencana yang belum diverifikasi mulai tanggal pindah dihapus;
     * yang sudah diverifikasi tetap dan dihitung sebagai sudah keluar dari saldo. Sisa
     * lot dan nomor urut tidak disentuh, jadi generate pertama melanjutkannya.
     * Ke verifikasi: isian manual dihapus; kanban dari mode per CO tetap berlaku.
     *
     * @param  Carbon  $since  awal shift tempat mode baru mulai berlaku
     */
    public function switchMode(int $conveyorId, string $mode, Carbon $since): array
    {
        if (!in_array($mode, [MasterConveyor::MODE_VERIFIKASI, MasterConveyor::MODE_PER_CO], true)) {
            return $this->gagal("Mode tidak dikenal: {$mode}.");
        }

        return DB::transaction(function () use ($conveyorId, $mode, $since) {
            $conveyor = MasterConveyor::withoutGlobalScope('restrictedByArea')
                ->whereKey($conveyorId)
                ->lockForUpdate()
                ->first();

            if (!$conveyor) {
                return $this->gagal('Conveyor tidak ditemukan.');
            }

            if ($tolak = $this->tolakSaatArsip()) {
                return $tolak;
            }

            if ($halangan = $this->halanganPindahMode($conveyor, $mode, $since)) {
                return $this->gagal(implode(' ', $halangan));
            }

            $dihapus = 0;
            if ($mode === MasterConveyor::MODE_PER_CO) {
                $dihapus = $this->cleanup->deleteUnlockedSchedulesInRange(
                    $since->copy()->startOfDay(), $since->copy()->addYears(10), $conveyor->id
                );
            } else {
                GenerateDraft::where('conveyor_id', $conveyor->id)->delete();
            }

            $lama = $conveyor->generate_mode;
            $conveyor->forceFill(['generate_mode' => $mode, 'generate_mode_since' => $since])->save();

            Log::warning('Mode generate conveyor dipindah', [
                'conveyor'          => $conveyor->conveyor,
                'dari'              => $lama,
                'ke'                => $mode,
                'sejak'             => $since->format('Y-m-d H:i'),
                'jadwal_dihapus'    => $dihapus,
            ]);

            return [
                'success'        => true,
                'message'        => "{$conveyor->conveyor}: mode {$lama} → {$mode} sejak {$since->format('d-m-Y H:i')}. "
                    . "{$dihapus} baris jadwal rencana yang belum diverifikasi dihapus.",
                'jadwal_dihapus' => $dihapus,
            ];
        });
    }

    /**
     * Peringatan bila isi CO sesudah generate ini melebihi kapasitas CO tersebut.
     *
     * @return array<int, string>
     */
    private function peringatanKapasitas(MasterConveyor $conveyor, array $slot, int $qtyBaru): array
    {
        $sudah = (int) AssySchedule::where('conveyor_id', $conveyor->id)
            ->whereDate('schedule', $slot['date'])
            ->where('shift', $slot['shift'])
            ->where('cutoff', $slot['cutoff'])
            ->where('is_lock', '!=', 0)
            ->sum('qty');

        $total = $sudah + $qtyBaru;

        if ($total <= $slot['cap']) {
            return [];
        }

        return [sprintf(
            '%s S%d CO%d %s berisi %d pcs, melebihi kapasitas CO %d pcs.',
            $conveyor->conveyor, $slot['shift'], $slot['cutoff'],
            Carbon::parse($slot['date'])->format('d-m-Y'), $total, $slot['cap']
        )];
    }

    private function hitungKanban(array $jadwal, \Closure $filter): int
    {
        if ($jadwal === []) {
            return 0;
        }

        return $filter(AssyScheduleCircuit::whereIn('assy_schedule_id', $jadwal))->count()
            + $filter(AssyScheduleShikake::whereIn('assy_schedule_id', $jadwal))->count();
    }

    private function hasil(KanbanGeneration $g, bool $ulang): array
    {
        return [
            'success'       => true,
            'duplicate'     => $ulang,
            'generation_id' => $g->id,
            'circuit_count' => $g->circuit_count,
            'shikake_count' => $g->shikake_count,
            'warnings'      => $g->warnings ?? [],
            'message'       => ($ulang ? 'Permintaan ini sudah diproses sebelumnya. ' : '')
                . sprintf('%d kanban circuit dan %d kanban shikake dibuat.', $g->circuit_count, $g->shikake_count),
        ];
    }

    private function gagal(string $pesan, ?string $kode = null): array
    {
        return ['success' => false, 'code' => $kode, 'message' => $pesan];
    }

    /**
     * Selama arsip berjalan saldo sedang dipindahkan ke saldo pindahan: generate, batal,
     * isian, dan pindah mode menunggu sampai selesai. Dipanggil sesudah conveyor dikunci,
     * sehingga generate yang sudah berjalan selesai lebih dulu sebelum arsip menghitung saldo.
     */
    private function tolakSaatArsip(): ?array
    {
        $arsip = ArsipLog::berjalan();

        return $arsip
            ? $this->gagal('Arsip data bulanan sedang berjalan (sejak ' . $arsip->mulai_at?->format('H:i')
                . '). Coba lagi beberapa menit lagi.', 'arsip')
            : null;
    }
}
