<?php

namespace App\Console\Commands;

use App\Models\MasterConveyor;
use App\Services\BalanceIntegrityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Kroscek keutuhan saldo kanban.
 *
 * Saldo seharusnya = Σ delta generate + Σ addition − Σ defect. Perintah ini
 * memeriksanya, menunjukkan kapan carry-over terputus, dan (dengan --fix)
 * menyelaraskan saldo ke angka yang dapat dipertanggungjawabkan.
 */
class KanbanCheckBalanceCommand extends Command
{
    protected $signature = 'kanban:check-balance
                            {--type=all : circuit, shikake, atau all}
                            {--conveyor= : Batasi ke satu conveyor (nama atau id)}
                            {--fix : Selaraskan saldo tersimpan ke hasil penjumlahan mutasi}
                            {--lebih : Dengan --fix: hanya turunkan saldo yang lebih besar dari mutasinya (stok semu), tidak pernah menaikkan}
                            {--breaks : Tampilkan titik putus carry-over}
                            {--limit=15 : Jumlah baris contoh yang ditampilkan}';

    protected $description = 'Periksa kecocokan saldo kanban dengan catatan mutasinya';

    public function handle(BalanceIntegrityService $pemeriksa): int
    {
        $types = $this->option('type') === 'all' ? ['circuit', 'shikake'] : [$this->option('type')];
        $conveyorId = null;
        if ($cari = trim((string) $this->option('conveyor'))) {
            $conveyorId = MasterConveyor::withoutGlobalScope('restrictedByArea')
                ->where(ctype_digit($cari) ? 'id' : 'conveyor', $cari)->value('id');
            if (!$conveyorId) {
                $this->error("Conveyor tidak ditemukan: {$cari}");

                return self::FAILURE;
            }
        }
        $limit = (int) $this->option('limit');
        $adaMasalah = false;

        foreach ($types as $type) {
            $this->newLine();
            $this->line(str_repeat('─', 78));
            $this->info(strtoupper($type));
            $this->line(str_repeat('─', 78));

            $hasil = $pemeriksa->check($type, $conveyorId);

            $this->line(sprintf(
                '  Item diperiksa : %d      Menyimpang : %d      Selisih total : %+d unit',
                $hasil['diperiksa'],
                $hasil['menyimpang'],
                $hasil['selisih_total']
            ));

            if (($hasil['tanpa_ledger'] ?? 0) > 0) {
                $this->line(sprintf(
                    '  <fg=gray>%d item dilewati: belum pernah masuk ledger, tidak ada dasar pembanding.</>',
                    $hasil['tanpa_ledger']
                ));
            }

            if ($hasil['menyimpang'] > 0) {
                $adaMasalah = true;
                $ragu  = $pemeriksa->titikAwalRagu($type, $conveyorId);
                $baris = collect($hasil['baris'])
                    ->map(fn ($b) => $b + ['ragu' => isset($ragu["{$b['conveyor_id']}|{$b['master_id']}"])])
                    ->sortBy(fn ($b) => [$b['ragu'], -abs($b['selisih'])])
                    ->values();
                $nRagu = $baris->where('ragu', true)->count();
                $lebih = $baris->filter(fn ($b) => $b['selisih'] > 0 && !$b['ragu']);

                if ($nRagu) {
                    $this->line("  <fg=gray>{$nRagu} item diragukan: tanggal pertamanya diverifikasi belakangan, jadi hitungan ini yang bisa keliru. Tidak diubah oleh --fix.</>");
                }
                if ($lebih->isNotEmpty()) {
                    $this->line(sprintf('  Stok semu (saldo lebih besar dari mutasinya, kanban dicetak kurang): %d item, %+d unit. Koreksi dengan --fix --lebih.',
                        $lebih->count(), $lebih->sum('selisih')));
                }

                $tampil = $baris->take($limit);
                $nama   = $this->namaItem($type, $tampil->pluck('master_id')->all());

                $this->newLine();
                $this->table(
                    ['Conveyor', $type === 'circuit' ? 'CCT No / Code' : 'Shikake', 'Sejak', 'Tersimpan', 'Seharusnya', 'Selisih', 'Generate', 'Addition', 'Defect', ''],
                    $tampil->map(fn ($b) => [
                        $b['conveyor'], $nama[$b['master_id']] ?? "id {$b['master_id']}", $b['sejak'],
                        $b['tersimpan'], $b['seharusnya'], sprintf('%+d', $b['selisih']),
                        $b['dari_generate'], $b['dari_addition'], $b['dari_defect'], $b['ragu'] ? 'diragukan' : '',
                    ])->all()
                );

                if ($baris->count() > $limit) {
                    $this->line('  ... dan ' . ($baris->count() - $limit) . ' item lain, selisihnya lebih kecil atau diragukan (--limit=' . $baris->count() . ' untuk semua).');
                }
            } else {
                $this->line('  <fg=green>Saldo cocok dengan catatan mutasinya.</>');
            }

            if ($this->option('breaks')) {
                $putus = $pemeriksa->carryOverBreaks($type, $conveyorId, $limit);

                $this->newLine();
                $this->line('  Titik putus carry-over (sisa_before tidak sama dengan sisa_after sebelumnya):');

                if (empty($putus)) {
                    $this->line('    <fg=green>Tidak ada.</>');
                } else {
                    $adaMasalah = true;
                    $this->table(
                        ['Conveyor', 'Master', 'Tanggal', 'Shift', 'Dari tanggal', 'Sisa akhir sebelumnya', 'Sisa awal di sini'],
                        array_map(fn ($p) => [
                            $p['conveyor'], $p['master_id'], $p['schedule_date'], $p['shift'],
                            $p['tgl_sebelumnya'], $p['after_sebelumnya'], $p['sisa_before'],
                        ], $putus)
                    );
                }
            }

            $dup = $pemeriksa->duplicateBarcodes($type);

            if ($dup['total'] > 0) {
                $adaMasalah = true;
                $this->newLine();
                $this->warn(sprintf(
                    '  %d barcode kanban dipakai lebih dari sekali — tanda nomor urut pernah di-reset ke 0.',
                    $dup['total']
                ));
            }

            if ($this->option('fix')) {
                $perbaikan = $pemeriksa->repair($type, $conveyorId, (bool) $this->option('lebih'));
                $this->newLine();
                $this->info(sprintf(
                    '  Diselaraskan: %d item (%+d unit), dilewati karena diragukan: %d item. Nomor urut TIDAK disentuh.',
                    $perbaikan['diperbaiki'],
                    -1 * $perbaikan['selisih_total'],
                    $perbaikan['diragukan']
                ));
            }
        }

        $this->newLine();

        if (!$this->option('fix') && $adaMasalah) {
            $this->warn('Ditemukan penyimpangan. Jalankan ulang dengan --fix untuk menyelaraskan saldo,');
            $this->warn('setelah memastikan penyebabnya (reset saldo / kanban terhapus) sudah tidak berulang.');
        }

        return self::SUCCESS;
    }

    /**
     * Nama yang tertulis di kanban, supaya barangnya bisa dicari untuk dihitung.
     *
     * @param  array<int, int>  $ids
     * @return array<int, string>  master id => nama
     */
    private function namaItem(string $type, array $ids): array
    {
        if ($type === 'circuit') {
            return DB::table('master_circuit')->whereIn('id', $ids)->get(['id', 'cct_no', 'cct_code', 'machine'])
                ->mapWithKeys(fn ($m) => [$m->id => trim("{$m->cct_no} / {$m->cct_code}", ' /') . ($m->machine ? " ({$m->machine})" : '')])->all();
        }

        return DB::table('master_shikake')->whereIn('id', $ids)->get(['id', 'process', 'machine', 'sequence'])
            ->mapWithKeys(fn ($m) => [$m->id => "{$m->process} {$m->machine} no. {$m->sequence}"])->all();
    }
}
