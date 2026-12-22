<?php

namespace App\Services;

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
use App\Services\Schedule\CoSequence;
use App\Services\Schedule\ScheduleCleanupService;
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
    ) {
    }

    /**
     * @param  array<string, int>  $items  assy => qty
     * @param  string  $token     token permintaan dari halaman; klik ganda dengan token
     *                            yang sama tidak membuat generate kedua
     * @param  bool    $allowPast hanya untuk uji pada data lama: izinkan CO yang jam
     *                            rakitnya sudah lewat
     */
    public function generate(
        int $conveyorId,
        string $date,
        int $shift,
        int $cutoff,
        array $items,
        string $token,
        User $user,
        bool $allowPast = false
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
            return DB::transaction(function () use ($conveyorId, $date, $shift, $cutoff, $isi, $token, $user) {
                // Generate, batal, dan pindah mode conveyor ini saling menunggu.
                $conveyor = MasterConveyor::withoutGlobalScope('restrictedByArea')
                    ->whereKey($conveyorId)
                    ->lockForUpdate()
                    ->first();

                if (!$conveyor) {
                    return $this->gagal('Conveyor tidak ditemukan.');
                }

                $sudah = KanbanGeneration::where('request_token', $token)->first();
                if ($sudah) {
                    return $this->hasil($sudah, true);
                }

                if (!$conveyor->isPerCo()) {
                    return $this->gagal("{$conveyor->conveyor} masih memakai Schedule Verification.");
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
                            'listing_id'           => $l->id,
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

                // Kanban lain yang menempel di jadwal ini (mestinya tidak ada) tidak boleh ikut terhapus.
                $asing = $this->hitungKanban($jadwal, fn ($q) => $q->where(fn ($w) => $w->whereNull('generation_id')->orWhere('generation_id', '!=', $generation->id)));
                if ($asing > 0) {
                    return $this->gagal('Jadwal generate ini memegang kanban lain, jadi tidak dibatalkan. Hubungi admin sistem.');
                }

                foreach (KanbanGenerationLog::where('generation_id', $generation->id)->get() as $row) {
                    $balance = $row->item_type === KanbanGenerationLog::TYPE_CIRCUIT
                        ? KanbanBalanceCircuit::where('conveyor_id', $conveyor->id)->where('master_circuit_id', $row->master_id)->first()
                        : KanbanBalanceShikake::where('conveyor_id', $conveyor->id)->where('master_shikake_id', $row->master_id)->first();

                    if (!$balance) {
                        continue;
                    }

                    $baru = (int) $balance->sisa - (int) $row->delta;
                    if ($baru < 0) {
                        // Sisa lot generate ini sudah terpakai mutasi lain (mis. defect).
                        Log::warning('Batal generate: sisa lot dibalik menjadi minus, dinolkan', [
                            'generation_id' => $generation->id,
                            'item_type'     => $row->item_type,
                            'master_id'     => $row->master_id,
                            'sisa'          => $balance->sisa,
                            'delta'         => $row->delta,
                        ]);
                        $baru = 0;
                    }

                    $balance->sisa = $baru;
                    $balance->save();
                }

                $kanbanCircuit = $jadwal ? AssyScheduleCircuit::whereIn('assy_schedule_id', $jadwal)->delete() : 0;
                $kanbanShikake = $jadwal ? AssyScheduleShikake::whereIn('assy_schedule_id', $jadwal)->delete() : 0;
                KanbanGenerationLog::where('generation_id', $generation->id)->delete();
                AssySchedule::where('generation_id', $generation->id)->delete();
                $generation->delete();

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
}
