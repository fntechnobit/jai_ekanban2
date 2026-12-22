<?php

namespace App\Imports\Concerns;

use App\Helpers\ImportHelper;
use App\Models\MasterAssy;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

/** Daftar assy satu circuit/shikake menurut tanda "1" di baris file import. */
trait SamakanAssy
{
    /** @var array<string, int>  nama assy => id master_assy */
    private array $idAssy = [];

    /**
     * Ditulis sekaligus, dan hanya bila daftarnya berubah. Conveyornya sedang dikunci dan satu file
     * bisa memuat 30 ribu relasi: menulisnya satu per satu menahan verifikasi, addition, dan sinkron
     * semua conveyor sampai 4 menit.
     */
    protected function samakanAssy(BelongsToMany $relasi, array $rowData, array $assyColumns): void
    {
        $ids = [];
        foreach ($assyColumns as $kolom => $nama) {
            $nilai = ImportHelper::cleanValue($rowData[$kolom] ?? null);
            if ($nilai === '1' || $nilai === 1) {
                $id = $this->idAssy[$nama] ??= (int) MasterAssy::firstOrCreate(['assy' => $nama])->id;
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);

        $lama = $relasi->newPivotQuery()->orderBy('id')->pluck($relasi->getRelatedPivotKeyName())
            ->map(fn ($id) => (int) $id)->all();
        if ($lama === $ids) {
            return;
        }

        $relasi->detach();
        $kini = now();
        foreach (array_chunk($ids, 500) as $potong) {
            DB::table($relasi->getTable())->insert(array_map(fn (int $id) => [
                $relasi->getForeignPivotKeyName() => $relasi->getParent()->getKey(),
                $relasi->getRelatedPivotKeyName() => $id,
                'created_at' => $kini,
                'updated_at' => $kini,
            ], $potong));
        }
    }
}
