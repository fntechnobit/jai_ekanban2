<?php

namespace Tests\Unit\Services\Schedule;

use App\Models\ListingStage;
use App\Services\Schedule\CoPlanner;
use App\Services\Schedule\CoSequence;
use App\Services\Schedule\DayScheduleBuilder;
use App\Services\Schedule\ListingAllocator;
use App\Services\Schedule\ScheduleCleanupService;
use App\Services\Schedule\ShiftCapacityCalculator;
use Tests\TestCase;

/**
 * Saran pembagian saldo ke CO (generate per CO).
 *
 * Tanpa sisa dari hari sebelumnya, saran harus sama persis dengan penyusun jadwal lama
 * (DayScheduleBuilder::allocate), karena itu acuan "logika CO5 sama seperti sebelumnya".
 * Angka acuan B3-ENG: normal 78, overtime 96.
 */
class CoPlannerTest extends TestCase
{
    private const NORMAL   = 78;
    private const OVERTIME = 96;

    private CoSequence $seq;
    private CoPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seq     = new CoSequence(new ShiftCapacityCalculator());
        $this->planner = new CoPlanner();
    }

    /** @param array<int, array{0:int,1:string,2:string,3:int}> $rows [id, assy, date, qty] urut FIFO */
    private function listing(array $rows): array
    {
        return array_map(fn ($r) => ['id' => $r[0], 'assy' => $r[1], 'date' => $r[2], 'qty' => $r[3]], $rows);
    }

    private function urutan(array $listings, int $shiftStart = 1): array
    {
        $hari = [];
        foreach ($listings as $l) {
            $hari[$l['date']]['demand'] = ($hari[$l['date']]['demand'] ?? 0) + $l['qty'];
        }

        return $this->seq->build($hari, self::NORMAL, self::OVERTIME, $shiftStart);
    }

    /** @return array<string, int> "shift|cutoff|listing" => qty */
    private function tanda(array $slots): array
    {
        $hasil = [];
        foreach ($slots as $key => $rows) {
            [, $shift, $co] = explode('|', $key);
            foreach ($rows as $r) {
                $k = "{$shift}|{$co}|{$r['listing_id']}";
                $hasil[$k] = ($hasil[$k] ?? 0) + $r['qty'];
            }
        }
        ksort($hasil);

        return $hasil;
    }

    /** Hasil penyusun jadwal lama untuk listing yang sama. */
    private function lama(array $listings, int $shiftStart = 1): array
    {
        $builder = new DayScheduleBuilder(new ShiftCapacityCalculator(), new ListingAllocator(), new ScheduleCleanupService());
        $models  = collect($listings)->map(fn ($l) => (new ListingStage())->forceFill([
            'id' => $l['id'], 'assy' => $l['assy'], 'assycode' => 'X', 'qty' => $l['qty'], 'seq' => $l['id'],
        ]));

        $plan  = $builder->allocate($models, [], [], self::NORMAL, self::OVERTIME, 1, $listings[0]['date'], $shiftStart);
        $hasil = [];
        foreach ($plan['schedules'] as $s) {
            $k = "{$s['shift']}|{$s['cutoff']}|{$s['listing_id']}";
            $hasil[$k] = ($hasil[$k] ?? 0) + $s['qty'];
        }
        ksort($hasil);

        return $hasil;
    }

    public function test_sama_dengan_penyusun_lama_hari_normal_dua_shift(): void
    {
        $l = $this->listing([[1, '7YA1E', '2026-09-30', 112], [2, '7YA6A', '2026-09-30', 6], [3, '7YA1A', '2026-09-30', 22]]);

        $this->assertSame($this->lama($l), $this->tanda($this->planner->plan($this->urutan($l), $l)['slots']));
    }

    public function test_sama_dengan_penyusun_lama_hari_lembur(): void
    {
        $l = $this->listing([[1, '7YA1E', '2026-10-07', 96], [2, '7YA1B', '2026-10-07', 80]]);
        $plan = $this->planner->plan($this->urutan($l), $l);

        $this->assertSame($this->lama($l), $this->tanda($plan['slots']));
        $this->assertSame([], $plan['sisa']);
    }

    public function test_sama_dengan_penyusun_lama_satu_shift_lembur_di_shift_dua(): void
    {
        $l = $this->listing([[1, 'A', '2026-12-21', 50], [2, 'B', '2026-12-21', 40]]);

        $this->assertSame($this->lama($l, 2), $this->tanda($this->planner->plan($this->urutan($l, 2), $l)['slots']));
    }

    public function test_co_yang_tertutup_tidak_diisi_sisanya_pindah_ke_co_dan_hari_berikutnya(): void
    {
        $l = $this->listing([[1, 'A', '2026-12-21', 70], [2, 'A', '2026-12-22', 30]]);
        $u = $this->urutan($l);

        // CO1–CO3 hari pertama sudah lewat.
        $plan = $this->planner->plan($u, $l, [], ['2026-12-21|1|1' => true, '2026-12-21|1|2' => true, '2026-12-21|1|3' => true]);

        $this->assertSame(19, CoPlanner::perAssy($plan['slots']['2026-12-21|1|4'])['A']);
        // Sisa hari pertama (70 - 19 = 51) diambil lebih dulu di hari kedua, baru listing hari kedua.
        $this->assertSame([['listing_id' => 1, 'assy' => 'A', 'date' => '2026-12-21', 'qty' => 21]], $plan['slots']['2026-12-22|1|1']);
        // Kapasitas yang tersisa 19 + 78 = 97 dari saldo 100: 3 pcs menunggu CO berikutnya.
        $this->assertSame(97, array_sum(array_map(fn ($rows) => array_sum(array_column($rows, 'qty')), $plan['slots'])));
        $this->assertSame([['listing_id' => 2, 'assy' => 'A', 'date' => '2026-12-22', 'qty' => 3]], $plan['sisa']);
    }

    public function test_listing_hari_depan_tidak_ditarik_maju_otomatis(): void
    {
        $l = $this->listing([[1, 'A', '2026-12-21', 10], [2, 'B', '2026-12-22', 30]]);
        $plan = $this->planner->plan($this->urutan($l), $l);

        $this->assertSame(['A' => 10], CoPlanner::perAssy($plan['slots']['2026-12-21|1|1']));
        $this->assertArrayNotHasKey('2026-12-21|1|2', $plan['slots']);
        $this->assertSame(['B' => 21], CoPlanner::perAssy($plan['slots']['2026-12-22|1|1']));
    }

    public function test_isian_manual_memakai_saldo_lebih_dulu_dan_co_itu_tidak_diberi_saran(): void
    {
        $l = $this->listing([[1, 'A', '2026-12-21', 40], [2, 'B', '2026-12-21', 30], [3, 'B', '2026-12-22', 50]]);
        $u = $this->urutan($l);

        // B ditarik maju 60 ke CO2 hari pertama: 30 dari listing hari pertama + 30 dari hari kedua.
        $plan = $this->planner->plan($u, $l, ['2026-12-21|1|2' => ['B' => 60]]);

        $this->assertSame([
            ['listing_id' => 2, 'assy' => 'B', 'date' => '2026-12-21', 'qty' => 30],
            ['listing_id' => 3, 'assy' => 'B', 'date' => '2026-12-22', 'qty' => 30],
        ], $plan['drafts']['2026-12-21|1|2']);
        $this->assertArrayNotHasKey('2026-12-21|1|2', $plan['slots']);
        $this->assertSame(['A' => 21], CoPlanner::perAssy($plan['slots']['2026-12-21|1|1']));
        $this->assertSame(['A' => 19], CoPlanner::perAssy($plan['slots']['2026-12-21|1|3']));
        $this->assertSame(['B' => 20], CoPlanner::perAssy($plan['slots']['2026-12-22|1|1']));
    }

    public function test_isian_manual_melebihi_saldo_tetap_terlihat(): void
    {
        $l = $this->listing([[1, 'A', '2026-12-21', 10]]);
        $plan = $this->planner->plan($this->urutan($l), $l, ['2026-12-21|1|1' => ['A' => 15]]);

        $this->assertSame(['listing_id' => null, 'assy' => 'A', 'date' => null, 'qty' => 5], end($plan['drafts']['2026-12-21|1|1']));
    }

    public function test_sisa_minus_ditutup_dari_listing_tertua_assy_yang_sama(): void
    {
        // Listing 1: SIREP mengurangi qty sesudah di-generate, sisanya -22.
        $listings = $this->listing([
            [1, 'A', '2026-12-21', -22],
            [2, 'A', '2026-12-22', 30],
            [3, 'B', '2026-12-22', 10],
            [4, 'A', '2026-12-23', 20],
        ]);
        $hasil = $this->planner->plan($this->urutan($this->listing([[2, 'A', '2026-12-22', 30], [3, 'B', '2026-12-22', 10], [4, 'A', '2026-12-23', 20]])), $listings);

        $saran = [];
        foreach ($hasil['slots'] as $rows) {
            foreach ($rows as $r) {
                $saran[$r['listing_id']] = ($saran[$r['listing_id']] ?? 0) + $r['qty'];
            }
        }

        // Saldo A = -22 + 30 + 20 = 28, jadi listing 2 hanya menyarankan 8.
        $this->assertSame([2 => 8, 3 => 10, 4 => 20], $saran);
    }
}
