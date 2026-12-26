<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Kunci area yang prosesnya sudah pindah ke e-Kanban v3 (master_area.pindah_v3_at terisi).
 *
 * Kanban area itu diverifikasi dan diprint di v3. Kalau dikerjakan juga di sini, dua kanban mendapat
 * barcode yang sama dan sisa lotnya berbeda. Yang ditutup: verifikasi, unverify, print, addition,
 * defect, listing manual, dan reset saldo. Melihat data dan history tetap bisa.
 *
 * Sengaja memakai DB::table: model MasterArea dan MasterConveyor dibatasi area user yang login.
 */
final class AreaPindah
{
    /** Untuk query yang sudah join master_conveyor: hanya conveyor yang masih dikerjakan di sini. */
    public const SQL_BELUM_PINDAH = 'NOT EXISTS (SELECT 1 FROM master_area AS area_pindah '
        . 'WHERE area_pindah.id = master_conveyor.master_area_id AND area_pindah.pindah_v3_at IS NOT NULL)';

    /**
     * Pesan penolakan bila area ini sudah pindah, atau null.
     *
     * $kunci = true dipakai di dalam transaksi yang menulis: tombol kunci area menunggu sampai
     * transaksi itu selesai, sehingga tidak ada verifikasi atau addition yang tersimpan sesudah
     * area dinyatakan terkunci dan datanya disalin ke v3.
     */
    public static function tolakArea(?int $areaId, bool $kunci = false): ?string
    {
        $area = $areaId === null ? null : DB::table('master_area')->where('id', $areaId)
            ->when($kunci, fn ($q) => $q->sharedLock())
            ->first(['area', 'pindah_v3_at']);

        return $area?->pindah_v3_at ? self::pesan([$area->area]) : null;
    }

    public static function tolakConveyor($conveyorId, bool $kunci = false): ?string
    {
        $areaId = DB::table('master_conveyor')->where('id', $conveyorId)->value('master_area_id');

        return self::tolakArea($areaId === null ? null : (int) $areaId, $kunci);
    }

    /** Untuk listing manual, yang menyimpan nama conveyor. */
    public static function tolakNamaConveyor(string $conveyor): ?string
    {
        $areaId = DB::table('master_conveyor')->where('conveyor', trim($conveyor))->whereNull('deleted_at')->value('master_area_id');

        return self::tolakArea($areaId === null ? null : (int) $areaId);
    }

    /**
     * Pesan penolakan bila ada kanban di daftar ini yang areanya sudah pindah.
     *
     * @param  array<int, string>  $groupIds  "assy_schedule_id-master_id"
     */
    public static function tolakPrint(array $groupIds): ?string
    {
        $jadwal = array_values(array_unique(array_map(fn ($g) => (int) explode('-', trim((string) $g), 2)[0], $groupIds)));
        $area   = [];

        foreach (array_chunk($jadwal, 500) as $ids) {
            $area = array_merge($area, DB::table('assy_schedule')
                ->join('master_conveyor', 'master_conveyor.id', '=', 'assy_schedule.conveyor_id')
                ->join('master_area', 'master_area.id', '=', 'master_conveyor.master_area_id')
                ->whereIn('assy_schedule.id', $ids)
                ->whereNotNull('master_area.pindah_v3_at')
                ->distinct()
                ->pluck('master_area.area')
                ->all());
        }

        return $area ? self::pesan(array_values(array_unique($area))) : null;
    }

    /** @return array<int, string>  id => nama area yang sudah pindah */
    public static function daftar(): array
    {
        return DB::table('master_area')->whereNotNull('pindah_v3_at')->whereNull('deleted_at')->orderBy('area')->pluck('area', 'id')->all();
    }

    /** @return array<int, int>  id conveyor di area yang sudah pindah */
    public static function conveyorIds(): array
    {
        return DB::table('master_conveyor')->whereIn('master_area_id', array_keys(self::daftar()))->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @param  array<int, string>  $area */
    public static function pesan(array $area): string
    {
        sort($area);

        return 'Area ' . implode(', ', $area) . ' sudah pindah ke e-Kanban v3. Lanjutkan pekerjaan ini di v3.';
    }
}
