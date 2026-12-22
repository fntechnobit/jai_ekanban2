<?php

namespace App\Support;

/**
 * Kanban di daftar print dikelompokkan per "jadwal-master" ("assy_schedule_id-master_id").
 *
 * Bulk print bisa ratusan grup sekaligus, dan ±50 PC melakukannya bersamaan di awal shift, jadi
 * grup dibaca sekaligus, bukan satu query per grup.
 */
final class GrupKanban
{
    /** Di atas ±1000 pasangan MariaDB mengubah IN menjadi subquery; tetap di bawah itu. */
    private const PER_QUERY = 500;

    /**
     * Pasangan [jadwal, master] unik menurut urutan $groupIds, dipotong per query. Id yang
     * bentuknya salah dibuang.
     *
     * @return array<int, array<string, array{0: int, 1: int}>>
     */
    public static function potong(array $groupIds): array
    {
        $pasangan = [];
        foreach ($groupIds as $groupId) {
            $p = explode('-', trim((string) $groupId), 2);
            if (count($p) === 2) {
                $pasangan[(int) $p[0] . '-' . (int) $p[1]] = [(int) $p[0], (int) $p[1]];
            }
        }

        return array_chunk($pasangan, self::PER_QUERY, true);
    }

    /**
     * Batasi query ke pasangan itu: dicari lewat index jadwal, lalu dicocokkan pasangannya.
     *
     * @param  array<string, array{0: int, 1: int}>  $pasangan  satu potong dari potong()
     */
    public static function batasi($query, string $tabel, string $kolomMaster, array $pasangan)
    {
        return $query
            ->whereIn("{$tabel}.assy_schedule_id", array_values(array_unique(array_column($pasangan, 0))))
            ->whereRaw("({$tabel}.assy_schedule_id, {$tabel}.{$kolomMaster}) IN (" . implode(',', array_fill(0, count($pasangan), '(?,?)')) . ')',
                array_merge(...array_values($pasangan)));
    }
}
