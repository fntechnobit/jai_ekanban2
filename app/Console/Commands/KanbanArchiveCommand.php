<?php

namespace App\Console\Commands;

use App\Services\ArsipService;
use Illuminate\Console\Command;

/**
 * Arsip data 1 bulan: data transaksi sebelum tanggal 1 bulan lalu dipindahkan ke file
 * .sql.gz lalu dihapus; sisa saldo generate per CO dibawa sebagai saldo pindahan.
 *
 * Otomatis: Task Scheduler Windows tiap tanggal 1 pukul 05:00 (jam kerja paling sepi) menjalankan
 *   C:\xampp\php\php.exe C:\xampp\htdocs\ekanban2\artisan kanban:archive
 * Manual: tombol "Arsipkan sekarang" di halaman Backup Database (menjalankan perintah ini
 * di latar). Lihat ArsipService.
 */
class KanbanArchiveCommand extends Command
{
    protected $signature = 'kanban:archive
                            {--batas= : Arsipkan data sebelum tanggal ini (Y-m-d), bawaan tanggal 1 bulan lalu}
                            {--pratinjau : Hanya tampilkan yang akan diarsip, tanpa mengubah apa pun}
                            {--optimize : Sesudah arsip, kecilkan file tabel (OPTIMIZE TABLE, bisa beberapa menit)}
                            {--user= : Id user yang menjalankan (dari tombol halaman Backup)}';

    protected $description = 'Arsip data transaksi lebih dari 1 bulan ke file, dengan saldo pindahan';

    public function handle(ArsipService $arsip): int
    {
        $batas = $this->option('batas') ?: $arsip->batasDefault();

        try {
            $arsip->validasiBatas($batas);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('pratinjau')) {
            $r = $arsip->rencana($batas);
            $this->info("Pratinjau arsip data sebelum {$batas} (tidak ada yang diubah):");
            $this->table(['Tabel', 'Baris diarsip'], collect($r['jumlah'])->map(fn ($n, $t) => [$t, number_format($n, 0, ',', '.')])->values()->all());
            $this->line("Ditahan karena masih dipakai jadwal sejak {$batas}: {$r['ditahan']['listing']} listing, {$r['ditahan']['jadwal']} jadwal.");
            if ($r['pindahan']) {
                $this->table(['Conveyor per CO', 'Assy', 'Saldo pindahan (pcs)'], array_map(fn ($p) => [$p['conveyor'], $p['assy'], $p['qty']], $r['pindahan']));
            } else {
                $this->line('Saldo pindahan baru: tidak ada.');
            }
            if (!config('arsip.aktif')) {
                $this->warn('Arsip belum diaktifkan (KANBAN_ARSIP_AKTIF=false): perintah tanpa --pratinjau akan ditolak.');
            }

            return self::SUCCESS;
        }

        try {
            $log = $arsip->jalankan(
                $batas,
                $this->option('user') ? (int) $this->option('user') : null,
                fn (string $pesan) => $this->line(now()->format('H:i:s') . '  ' . $pesan),
                (bool) $this->option('optimize')
            );
        } catch (\Throwable $e) {
            // Dijalankan Task Scheduler atau tombol halaman, keluaran perintah ini tidak dibaca
            // siapa pun: sebab kegagalan harus ada di laravel.log.
            report($e);
            $this->error('Arsip gagal: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info($log->pesan);
        if ($log->file) {
            $this->line('File: ' . $log->file);
        }

        return self::SUCCESS;
    }
}
