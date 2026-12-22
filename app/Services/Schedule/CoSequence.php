<?php

namespace App\Services\Schedule;

use Carbon\CarbonImmutable;

/**
 * Urutan CO rakit milik satu conveyor, dan jadwal print tiap CO (generate per CO).
 *
 * Murni, tanpa database. Setiap hari yang punya listing:
 *
 *   - shift yang jalan: resolveShiftCount dari demand penuh hari itu, lalu
 *     runningShifts (hari 1 shift memakai shift_start master, tetap per CV);
 *   - CO1–CO4 di setiap shift yang jalan;
 *   - CO5 di setiap shift yang jalan bila hari itu lembur: SIREP menandai lembur
 *     (is_overtime) ATAU demand melebihi kapasitas normal (isOvertimeDay).
 *
 * Kapasitas tiap CO sama dengan penjadwalan assy lama: CO1–CO4 dari
 * calculateCutoffDistribution, CO5 dari preMapCutoff5 atas demand penuh hari itu.
 * Bila SIREP menandai lembur tetapi qty muat di kapasitas normal, CO5 tetap ada di
 * urutan dengan kapasitas 0.
 *
 * Jadwal print sebuah CO = CO 2 langkah sebelumnya di urutan CV itu sendiri.
 *
 * Satu slot: ['key' => 'Y-m-d|shift|cutoff', 'date' => 'Y-m-d', 'shift' => int,
 *             'cutoff' => int, 'cap' => int]
 */
class CoSequence
{
    /** Jam mulai shift (jam ke-). Setiap CO 2 jam. */
    public const SHIFT_START_HOUR = [1 => 7, 2 => 19];
    public const CO_HOURS = 2;

    /** Jarak jadwal print: dicetak saat CO 2 langkah sebelumnya dirakit. */
    public const PRINT_AHEAD = 2;

    public function __construct(private readonly ShiftCapacityCalculator $calculator)
    {
    }

    /**
     * @param  array<string, array{demand:int, sirep_overtime?:bool}>  $days  per tanggal Y-m-d
     * @return array<int, array{key:string,date:string,shift:int,cutoff:int,cap:int}>
     */
    public function build(array $days, int $normalCapacity, ?int $overtimeCapacity, int $shiftStart = 1): array
    {
        if ($normalCapacity <= 0) {
            return [];
        }

        ksort($days);
        $urutan = [];

        foreach ($days as $date => $info) {
            foreach ($this->day((string) $date, (int) ($info['demand'] ?? 0), (bool) ($info['sirep_overtime'] ?? false),
                $normalCapacity, $overtimeCapacity, $shiftStart) as $slot) {
                $urutan[] = $slot;
            }
        }

        return $urutan;
    }

    /**
     * Slot satu hari.
     *
     * @return array<int, array{key:string,date:string,shift:int,cutoff:int,cap:int}>
     */
    public function day(
        string $date,
        int $demand,
        bool $sirepOvertime,
        int $normalCapacity,
        ?int $overtimeCapacity,
        int $shiftStart = 1
    ): array {
        if ($demand <= 0 || $normalCapacity <= 0) {
            return [];
        }

        $ambang      = $this->calculator->effectiveOvertimeCapacity($normalCapacity, $overtimeCapacity);
        $jumlahShift = $this->calculator->resolveShiftCount($ambang, $demand);
        $lemburQty   = $this->calculator->isOvertimeDay($normalCapacity, $jumlahShift, $demand);
        $adaCo5      = $lemburQty || $sirepOvertime;

        $kapasitas = $this->calculator->calculateShiftCapacities($normalCapacity, [], $jumlahShift, $shiftStart);
        $this->calculator->preMapCutoff5($kapasitas, $normalCapacity, $ambang, $demand, $lemburQty);

        $slot = [];
        foreach ($kapasitas as $shift => $caps) {
            foreach ([1, 2, 3, 4, 5] as $co) {
                if ($co === 5 && !$adaCo5) {
                    continue;
                }
                $slot[] = [
                    'key'    => self::key($date, (int) $shift, $co),
                    'date'   => $date,
                    'shift'  => (int) $shift,
                    'cutoff' => $co,
                    'cap'    => (int) ($caps['c' . $co] ?? 0),
                ];
            }
        }

        return $slot;
    }

    /**
     * Slot jadwal print untuk CO $key: 2 langkah sebelumnya di urutan. Null bila CO itu
     * termasuk dua CO pertama urutan (dicetak sebelum urutan dimulai) atau tidak ada di urutan.
     */
    public static function printSlot(array $urutan, string $key): ?array
    {
        foreach (array_values($urutan) as $i => $slot) {
            if ($slot['key'] === $key) {
                return $i >= self::PRINT_AHEAD ? array_values($urutan)[$i - self::PRINT_AHEAD] : null;
            }
        }

        return null;
    }

    public static function find(array $urutan, string $key): ?array
    {
        foreach ($urutan as $slot) {
            if ($slot['key'] === $key) {
                return $slot;
            }
        }

        return null;
    }

    public static function key(string $date, int $shift, int $cutoff): string
    {
        return $date . '|' . $shift . '|' . $cutoff;
    }

    /** Jam mulai rakit CO ini. S2 CO4–CO5 jatuh di tanggal berikutnya. */
    public static function startsAt(string $date, int $shift, int $cutoff): CarbonImmutable
    {
        $jam = (self::SHIFT_START_HOUR[$shift] ?? 7) + ($cutoff - 1) * self::CO_HOURS;

        return CarbonImmutable::parse($date)->startOfDay()->addHours($jam);
    }

    public static function endsAt(string $date, int $shift, int $cutoff): CarbonImmutable
    {
        return self::startsAt($date, $shift, $cutoff)->addHours(self::CO_HOURS);
    }
}
