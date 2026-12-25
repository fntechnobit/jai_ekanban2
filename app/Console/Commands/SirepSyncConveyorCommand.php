<?php

namespace App\Console\Commands;

use App\Services\SirepConveyorSyncService;
use Illuminate\Console\Command;

/**
 * Perbarui kapasitas normal dan lembur conveyor dari API SIREP. Nama, status aktif, dan
 * daftar conveyor tidak diubah.
 *
 * Aturannya ada di SirepConveyorSyncService, dipakai bersama tombol Sync di layar Master
 * Conveyor. Tanpa --apply perintah ini hanya menampilkan pratinjau. Kapasitas yang diisi
 * manual tidak ditimpa; sinkronkan dari layar Master Conveyor bila memang mau diganti.
 */
class SirepSyncConveyorCommand extends Command
{
    protected $signature = 'sirep:sync-conveyor
                            {--apply : Tulis perubahan ke master_conveyor (tanpa ini hanya pratinjau)}';

    protected $description = 'Perbarui kapasitas conveyor dari API SIREP';

    public function handle(SirepConveyorSyncService $syncer): int
    {
        $apply  = (bool) $this->option('apply');
        $result = $syncer->sync($apply);

        if (!$result['success']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->table(
            ['Conveyor', 'Nama SIREP', 'Normal lama', 'Normal SIREP', 'Lembur lama', 'Lembur SIREP', 'Keterangan'],
            array_map(fn ($r) => [
                $r['conveyor'] ?? '-',
                $r['sirep_name'] ?? 'tidak ada',
                $r['capacity_lama'] ?? '-',
                $r['normal_capacity'] ?? '-',
                $r['overtime_lama'] ?? '-',
                $r['overtime_capacity'] ?? '-',
                $r['status'],
            ], $result['rows'])
        );

        $this->newLine();

        if (!$apply) {
            $this->warn('Pratinjau saja — tidak ada yang ditulis. Tambahkan --apply untuk menerapkan.');
        }

        $this->info($result['message']);

        return self::SUCCESS;
    }
}
