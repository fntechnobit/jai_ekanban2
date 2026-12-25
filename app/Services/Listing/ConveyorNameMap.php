<?php

namespace App\Services\Listing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pemetaan nama conveyor lokal (master_conveyor.conveyor) ↔ nama di SIREP.
 *
 * Nama conveyor milik e-Kanban dan boleh berbeda dengan SIREP. SIREP tetap
 * dihubungi dengan namanya sendiri, sedangkan listing disimpan dengan nama lokal —
 * sekitar 20 query mencocokkan listing_stage.conveyor dengan master_conveyor.conveyor,
 * dan semuanya tetap benar tanpa diubah.
 *
 *   nama SIREP = sirep_conveyor_code bila terisi, selain itu nama lokal
 *
 * Dibaca tanpa pembatasan area pengguna: ini data identitas, bukan data tampilan.
 */
class ConveyorNameMap
{
    /** @var array<string, string>|null  nama lokal => nama SIREP */
    private ?array $map = null;

    /** @var array<string, string>|null  nama SIREP => nama lokal */
    private ?array $inverse = null;

    /**
     * Nama SIREP untuk sekumpulan nama lokal. Nama yang tidak dikenal dipakai apa adanya.
     *
     * @param  array<int, string>  $localNames
     * @return array<string, string>  nama lokal => nama SIREP
     */
    public function toSirep(array $localNames): array
    {
        $map = $this->map();
        $hasil = [];

        foreach ($localNames as $local) {
            $local = trim((string) $local);

            if ($local !== '') {
                $hasil[$local] = $map[$local] ?? $local;
            }
        }

        return $hasil;
    }

    /**
     * Kebalikan toSirep() untuk nama-nama yang diminta. Bila dua conveyor lokal memakai
     * nama SIREP yang sama, yang pertama dipakai dan kejadiannya dicatat.
     *
     * @param  array<string, string>  $localToSirep  hasil toSirep()
     * @return array<string, string>  nama SIREP => nama lokal
     */
    public function invert(array $localToSirep): array
    {
        $hasil = [];

        foreach ($localToSirep as $local => $sirep) {
            if (isset($hasil[$sirep]) && $hasil[$sirep] !== $local) {
                Log::warning('Dua conveyor lokal memakai nama SIREP yang sama; listing masuk ke yang pertama', [
                    'sirep'   => $sirep,
                    'dipakai' => $hasil[$sirep],
                    'diabaikan' => $local,
                ]);

                continue;
            }

            $hasil[$sirep] = $local;
        }

        return $hasil;
    }

    /**
     * Nama lokal untuk satu nama SIREP, atau nama itu sendiri bila tidak ada padanannya.
     */
    public function toLocal(string $sirepName): string
    {
        $sirepName = trim($sirepName);

        if ($this->inverse === null) {
            $this->inverse = [];

            foreach ($this->map() as $local => $sirep) {
                $this->inverse[$sirep] ??= $local;
            }
        }

        return $this->inverse[$sirepName] ?? $sirepName;
    }

    /** @return array<string, string> */
    private function map(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }

        $this->map = [];

        // Urut id: bila ada nama SIREP ganda, conveyor yang lebih lama didahulukan.
        $rows = DB::table('master_conveyor')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['conveyor', 'sirep_conveyor_code']);

        foreach ($rows as $row) {
            $local = trim((string) $row->conveyor);

            if ($local === '' || isset($this->map[$local])) {
                continue;
            }

            $sirep = trim((string) $row->sirep_conveyor_code);
            $this->map[$local] = $sirep !== '' ? $sirep : $local;
        }

        return $this->map;
    }
}
