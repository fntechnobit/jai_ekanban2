<?php

namespace App\Console\Commands;

use App\Models\ArsipLog;
use App\Models\KanbanGeneration;
use App\Models\MasterConveyor;
use App\Services\BalanceIntegrityService;
use App\Services\BalanceReportService;
use App\Services\SaldoService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pemeriksaan harian conveyor Generate Kanban per CO (uji coba Tahap 4 dan sesudahnya).
 *
 * Hanya membaca. Yang diperiksa per conveyor per CO:
 *   1. Kanban kurang/ganda: jumlah kanban tiap generate = kanban_count di ledger =
 *      jumlah yang tercatat di kanban_generation.
 *   2. Barcode kembar dan nomor urut kembar per item.
 *   3. Cek integritas saldo (sama dengan halaman cek integritas).
 *   4. Balance Report tanggal itu: kolom check harus 0.
 *   5. Saldo SIREP minus: SIREP mengurangi qty listing sesudah di-generate.
 *   6. Listing yang tanggalnya sudah lewat tetapi belum di-generate (info).
 *
 * Kode keluar 1 bila ada temuan 1–5, supaya bisa dipantau dari Task Scheduler.
 */
class KanbanCekPerCoCommand extends Command
{
    protected $signature = 'kanban:cek-per-co
                            {--conveyor= : Batasi ke satu conveyor (nama di e-Kanban)}
                            {--date= : Tanggal Balance Report yang diperiksa (Y-m-d), bawaan kemarin}';

    protected $description = 'Periksa kanban kurang/ganda, saldo, dan Balance Report conveyor Generate Kanban per CO';

    public function handle(BalanceIntegrityService $integ, BalanceReportService $report, SaldoService $saldo): int
    {
        $tanggal = $this->option('date') ? Carbon::parse($this->option('date'))->format('Y-m-d') : Carbon::yesterday()->format('Y-m-d');

        $conveyors = MasterConveyor::withoutGlobalScope('restrictedByArea')
            ->where('generate_mode', MasterConveyor::MODE_PER_CO)
            ->when($this->option('conveyor'), fn ($q, $n) => $q->where('conveyor', trim($n)))
            ->orderBy('conveyor')
            ->get();

        if ($conveyors->isEmpty()) {
            $this->warn('Tidak ada conveyor Generate Kanban per CO' . ($this->option('conveyor') ? ' dengan nama itu' : '') . '.');

            return self::SUCCESS;
        }

        $temuan = 0;
        $batasArsip = ArsipLog::batasBerlaku();
        $this->info("Pemeriksaan Generate Kanban per CO — Balance Report {$tanggal}, " . now()->format('d-m-Y H:i'));

        foreach ($conveyors as $cv) {
            $this->line('');
            $this->line("<options=bold>{$cv->conveyor}</> (per CO sejak " . $cv->generate_mode_since?->format('d-m-Y H:i') . ')');
            $masalah = [];

            // 1. Kanban kurang/ganda per generate. Generate sebelum batas arsip sebagian datanya
            //    (kanban atau ledger) sudah dipindah ke file arsip, jadi tidak ikut diperiksa.
            $gens = KanbanGeneration::where('conveyor_id', $cv->id)
                ->when($batasArsip, fn ($q) => $q->where('schedule_date', '>=', $batasArsip))
                ->get(['id', 'schedule_date', 'shift', 'cutoff', 'circuit_count', 'shikake_count']);
            $kanban = $this->hitungPerGenerate($gens->pluck('id')->all());
            $ledger = DB::table('kanban_generation_log')->whereIn('generation_id', $gens->pluck('id'))
                ->groupBy('generation_id')->selectRaw('generation_id, SUM(kanban_count) n')->pluck('n', 'generation_id');
            foreach ($gens as $g) {
                $n = $kanban[$g->id] ?? 0;
                $l = (int) ($ledger[$g->id] ?? 0);
                if ($n !== $l || $n !== $g->circuit_count + $g->shikake_count) {
                    $masalah[] = sprintf('Generate #%d (%s S%d CO%d): kanban %d, ledger %d, tercatat %d',
                        $g->id, $g->schedule_date->format('d-m'), $g->shift, $g->cutoff, $n, $l, $g->circuit_count + $g->shikake_count);
                }
            }
            $this->line("  Generate: {$gens->count()}, kanban " . array_sum($kanban));

            // 2. Barcode dan nomor urut kembar
            foreach (['circuit' => 'master_circuit_id', 'shikake' => 'master_shikake_id'] as $t => $kol) {
                $dasar = DB::table("assy_schedule_{$t} as k")->join('assy_schedule as s', 's.id', '=', 'k.assy_schedule_id')
                    ->where('s.conveyor_id', $cv->id);
                $kembar = (clone $dasar)->groupBy('k.barcode_kanban')->havingRaw('COUNT(*) > 1')->pluck('k.barcode_kanban');
                if ($kembar->isNotEmpty()) {
                    $masalah[] = "Barcode {$t} kembar: " . $kembar->take(5)->implode(', ') . ($kembar->count() > 5 ? ' dst.' : '');
                }
                $nomor = (clone $dasar)->groupBy("k.{$kol}", 'k.nomor_urut')->havingRaw('COUNT(*) > 1')->count(DB::raw(1));
                if ($nomor > 0) {
                    $masalah[] = "Nomor urut {$t} kembar pada {$nomor} pasangan item × nomor";
                }
            }

            // 3. Integritas saldo
            foreach (['circuit', 'shikake'] as $t) {
                $c = $integ->check($t, $cv->id);
                if ($c['menyimpang'] > 0) {
                    $masalah[] = "Integritas saldo {$t}: {$c['menyimpang']} item menyimpang, selisih {$c['selisih_total']}";
                }
            }

            // 4. Balance Report
            $rep = $report->buildRows($tanggal, $cv->id);
            $salah = array_filter($rep['rows'], fn ($r) => $r['check'] !== 0);
            foreach (array_slice($salah, 0, 5) as $r) {
                $masalah[] = "Balance Report {$tanggal} {$r['item_type']} {$r['code']}: check {$r['check']}";
            }
            if (count($salah) > 5) {
                $masalah[] = 'Balance Report: ' . (count($salah) - 5) . ' item lain dengan check bukan 0';
            }
            $this->line('  Balance Report ' . $tanggal . ': ' . count($rep['rows']) . ' item');

            // 5 & 6. Saldo SIREP
            $listings = $saldo->listings($cv);
            foreach ($saldo->perAssy($listings) as $assy => $q) {
                if ($q < 0) {
                    $masalah[] = "Saldo {$assy} minus {$q}: SIREP mengurangi qty sesudah di-generate; kanbannya lebih";
                }
            }
            $hariIni = now()->format('Y-m-d');
            $tertinggal = $listings->filter(fn ($l) => empty($l->pindahan_id) && $l->date < $hariIni && $l->sisa > 0);
            if ($tertinggal->isNotEmpty()) {
                $this->line('  <fg=yellow>Info:</> listing tanggal lewat belum di-generate: '
                    . $tertinggal->groupBy('assy')->map(fn ($g, $a) => $a . ' ' . $g->sum('sisa'))->implode(', ')
                    . ' (masuk saran CO berikutnya)');
            }
            $pindahan = $listings->filter(fn ($l) => !empty($l->pindahan_id) && $l->sisa !== 0);
            if ($pindahan->isNotEmpty()) {
                $this->line('  <fg=yellow>Info:</> saldo pindahan (sisa listing yang sudah diarsip): '
                    . $pindahan->groupBy('assy')->map(fn ($g, $a) => $a . ' ' . $g->sum('sisa'))->implode(', '));
            }

            if ($masalah === []) {
                $this->line('  <fg=green>OK</> tidak ada temuan');
            } else {
                foreach ($masalah as $m) {
                    $this->line("  <fg=red>TEMUAN</> {$m}");
                }
                $temuan += count($masalah);
            }
        }

        $this->line('');
        if ($temuan > 0) {
            $this->error("{$temuan} temuan. Laporkan beserta keluaran ini.");

            return self::FAILURE;
        }
        $this->info('Semua pemeriksaan bersih.');

        return self::SUCCESS;
    }

    /** @return array<int, int> generation_id => jumlah kanban circuit + shikake */
    private function hitungPerGenerate(array $ids): array
    {
        $hasil = [];
        foreach (['circuit', 'shikake'] as $t) {
            foreach (array_chunk($ids, 500) as $potong) {
                DB::table("assy_schedule_{$t} as k")->join('assy_schedule as s', 's.id', '=', 'k.assy_schedule_id')
                    ->whereIn('s.generation_id', $potong)
                    ->groupBy('s.generation_id')->selectRaw('s.generation_id g, COUNT(*) n')
                    ->get()->each(function ($r) use (&$hasil) {
                        $hasil[(int) $r->g] = ($hasil[(int) $r->g] ?? 0) + (int) $r->n;
                    });
            }
        }

        return $hasil;
    }
}
