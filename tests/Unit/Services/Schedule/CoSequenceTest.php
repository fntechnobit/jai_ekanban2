<?php

namespace Tests\Unit\Services\Schedule;

use App\Services\Schedule\CoSequence;
use App\Services\Schedule\ShiftCapacityCalculator;
use Tests\TestCase;

/**
 * Urutan CO per conveyor dan jadwal print +2 CO.
 *
 * Angka acuan B3-ENG: normal 78 (CO1 21, CO2–CO4 19), overtime 96 (jatah CO5 18).
 */
class CoSequenceTest extends TestCase
{
    private CoSequence $seq;

    private const NORMAL   = 78;
    private const OVERTIME = 96;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seq = new CoSequence(new ShiftCapacityCalculator());
    }

    private function keys(array $urutan): array
    {
        return array_column($urutan, 'key');
    }

    private function caps(array $urutan): array
    {
        return array_column($urutan, 'cap', 'key');
    }

    public function test_hari_normal_satu_shift_empat_co(): void
    {
        $u = $this->seq->build(['2026-12-21' => ['demand' => 70]], self::NORMAL, self::OVERTIME, 1);

        $this->assertSame(['2026-12-21|1|1', '2026-12-21|1|2', '2026-12-21|1|3', '2026-12-21|1|4'], $this->keys($u));
        $this->assertSame([21, 19, 19, 19], array_column($u, 'cap'));
    }

    public function test_cv_satu_shift_tetap_di_shift_mulai_master(): void
    {
        $u = $this->seq->build(['2026-12-21' => ['demand' => 70], '2026-12-22' => ['demand' => 60]], self::NORMAL, self::OVERTIME, 2);

        $this->assertSame([2], array_values(array_unique(array_column($u, 'shift'))));
        $this->assertCount(8, $u);
    }

    public function test_lembur_dari_qty_menambah_co5_berisi_kelebihan(): void
    {
        $u = $this->seq->build(['2026-12-21' => ['demand' => 90]], self::NORMAL, self::OVERTIME, 1);

        $this->assertSame(['2026-12-21|1|1', '2026-12-21|1|2', '2026-12-21|1|3', '2026-12-21|1|4', '2026-12-21|1|5'], $this->keys($u));
        $this->assertSame(12, $this->caps($u)['2026-12-21|1|5']);
    }

    public function test_lembur_sirep_tanpa_kelebihan_qty_co5_ada_dengan_kapasitas_nol(): void
    {
        $u = $this->seq->build(['2026-12-21' => ['demand' => 70, 'sirep_overtime' => true]], self::NORMAL, self::OVERTIME, 1);

        $this->assertSame('2026-12-21|1|5', end($u)['key']);
        $this->assertSame(0, end($u)['cap']);
    }

    public function test_dua_shift_lembur_co5_di_setiap_shift(): void
    {
        // 176 > 2 x 78: S1 penuh sampai 96 (CO5 18), S2 78 + CO5 2.
        $u = $this->seq->build(['2026-10-07' => ['demand' => 176]], self::NORMAL, self::OVERTIME, 1);

        $this->assertCount(10, $u);
        $this->assertSame(18, $this->caps($u)['2026-10-07|1|5']);
        $this->assertSame(2, $this->caps($u)['2026-10-07|2|5']);
        $this->assertSame(176, array_sum(array_column($u, 'cap')));
    }

    public function test_dua_shift_tanpa_lembur_tanpa_co5(): void
    {
        $u = $this->seq->build(['2026-09-30' => ['demand' => 140]], self::NORMAL, self::OVERTIME, 2);

        $this->assertCount(8, $u);
        $this->assertSame([1, 1, 1, 1, 2, 2, 2, 2], array_column($u, 'shift'));
        $this->assertNotContains(5, array_column($u, 'cutoff'));
    }

    public function test_hari_tanpa_listing_tidak_punya_co_dan_print_melompatinya(): void
    {
        $u = $this->seq->build([
            '2026-12-21' => ['demand' => 70],
            '2026-12-22' => ['demand' => 0],
            '2026-12-23' => ['demand' => 70],
        ], self::NORMAL, self::OVERTIME, 1);

        $this->assertCount(8, $u);
        $this->assertNull(CoSequence::printSlot($u, '2026-12-21|1|1'));
        $this->assertNull(CoSequence::printSlot($u, '2026-12-21|1|2'));
        $this->assertSame('2026-12-21|1|1', CoSequence::printSlot($u, '2026-12-21|1|3')['key']);
        // CO1 hari berikutnya yang jalan dicetak saat CO3 hari sebelumnya.
        $this->assertSame('2026-12-21|1|3', CoSequence::printSlot($u, '2026-12-23|1|1')['key']);
    }

    public function test_print_dua_langkah_melewati_co5_lembur(): void
    {
        $u = $this->seq->build(['2026-12-21' => ['demand' => 90], '2026-12-22' => ['demand' => 70]], self::NORMAL, self::OVERTIME, 1);

        $this->assertSame('2026-12-21|1|4', CoSequence::printSlot($u, '2026-12-22|1|1')['key']);
        $this->assertSame('2026-12-21|1|5', CoSequence::printSlot($u, '2026-12-22|1|2')['key']);
    }

    public function test_tanpa_kapasitas_tidak_ada_urutan(): void
    {
        $this->assertSame([], $this->seq->build(['2026-12-21' => ['demand' => 70]], 0, null, 1));
    }

    public function test_jam_rakit(): void
    {
        $this->assertSame('2026-12-21 07:00', CoSequence::startsAt('2026-12-21', 1, 1)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-21 17:00', CoSequence::endsAt('2026-12-21', 1, 5)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-22 01:00', CoSequence::startsAt('2026-12-21', 2, 4)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-22 05:00', CoSequence::endsAt('2026-12-21', 2, 5)->format('Y-m-d H:i'));
    }
}
