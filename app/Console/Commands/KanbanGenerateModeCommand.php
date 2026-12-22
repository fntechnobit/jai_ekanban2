<?php

namespace App\Console\Commands;

use App\Models\MasterConveyor;
use App\Services\GenerateKanbanService;
use App\Services\Schedule\CoSequence;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Pindahkan satu conveyor antara Schedule Verification dan Generate Kanban per CO.
 *
 * Dipakai untuk uji coba per conveyor (mulai C4). Pindah dilakukan di awal shift:
 * jadwal yang sudah diverifikasi tetap dan dihitung sebagai sudah keluar dari saldo,
 * jadwal rencana yang belum diverifikasi mulai tanggal itu dihapus. Tanpa --apply
 * hanya menampilkan apa yang akan terjadi.
 */
class KanbanGenerateModeCommand extends Command
{
    protected $signature = 'kanban:generate-mode
                            {conveyor : Nama conveyor di e-Kanban}
                            {mode=per_co : per_co atau verifikasi}
                            {--date= : Tanggal mulai (Y-m-d), bawaan hari ini}
                            {--shift=1 : Shift mulai (1 = 07.00, 2 = 19.00)}
                            {--apply : Terapkan (tanpa ini hanya pratinjau)}';

    protected $description = 'Pindahkan conveyor ke Generate Kanban per CO atau kembali ke Schedule Verification';

    public function handle(GenerateKanbanService $service): int
    {
        $conveyor = MasterConveyor::withoutGlobalScope('restrictedByArea')
            ->where('conveyor', trim((string) $this->argument('conveyor')))
            ->first();

        if (!$conveyor) {
            $this->error('Conveyor tidak ditemukan: ' . $this->argument('conveyor'));

            return self::FAILURE;
        }

        $mode  = (string) $this->argument('mode');
        $shift = (int) $this->option('shift');

        if (!in_array($shift, [1, 2], true)) {
            $this->error('Shift harus 1 atau 2.');

            return self::FAILURE;
        }

        $tanggal = Carbon::parse($this->option('date') ?: Carbon::today())->format('Y-m-d');
        $sejak   = Carbon::parse(CoSequence::startsAt($tanggal, $shift, 1));

        $this->line(sprintf(
            '%s: %s → %s, mulai S%d %s (%s).',
            $conveyor->conveyor, $conveyor->generate_mode, $mode, $shift,
            Carbon::parse($tanggal)->format('d-m-Y'), $sejak->format('H:i')
        ));

        if ($halangan = $service->halanganPindahMode($conveyor, $mode, $sejak)) {
            $this->error('Belum bisa dipindah:');
            foreach ($halangan as $h) {
                $this->line('  - ' . $h);
            }

            return self::FAILURE;
        }

        if (!$this->option('apply')) {
            $this->warn('Pratinjau saja — tidak ada yang diubah. Tambahkan --apply untuk menerapkan.');

            return self::SUCCESS;
        }

        $hasil = $service->switchMode($conveyor->id, $mode, $sejak);

        if (!$hasil['success']) {
            $this->error($hasil['message']);

            return self::FAILURE;
        }

        $this->info($hasil['message']);

        return self::SUCCESS;
    }
}
