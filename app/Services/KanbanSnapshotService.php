<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Salinan kolom master yang dicetak di tiket kanban.
 *
 * Generate menyimpan salinan ini (lihat KanbanGeneratorService) dan kanban menunjuk ke
 * sana lewat snapshot_id. Print, print ulang, dan History menimpakan salinan ke baris
 * yang dibaca dari master, sehingga master yang diubah sesudah generate tidak mengubah
 * tiket yang sudah terbit. Kanban tanpa snapshot_id (terbit sebelum fitur ini) tetap
 * memakai master apa adanya.
 *
 * Yang disalin hanya isi tiket. Filter dan urutan halaman Print (mesin, tipe, sequence)
 * tetap memakai master sekarang, karena itu yang menentukan di mana kanban dicetak.
 * Lot kanban tidak ikut di sini: ia sudah tersimpan per kanban di qty_kanban.
 */
class KanbanSnapshotService
{
    /**
     * Kolom master_circuit yang tercetak di tiket — sama dengan daftar select di
     * EkanbanCircuitService::getCircuitsForPrint, tanpa qty.
     */
    public const CIRCUIT_FIELDS = [
        'type', 'cct_no', 'cct_code', 'family', 'cust_no', 'kind', 'size', 'col', 'cl',
        'machine', 'machine_twist', 'memory_twist', 'sequence', 'sequence_2',
        'terminal_1', 'note_1', 'gold_1', 'strip_1', 'acc_1', 'acc_1a', 'acc_1b', 'acc_1c', 'tube_1', 'mark_1',
        'terminal_2', 'note_2', 'gold_2', 'strip_2', 'acc_2', 'acc_2a', 'acc_2b', 'acc_2c', 'tube_2', 'mark_2',
        'address', 'ta', 'tb', 't01', 't02', 't03', 't04', 't05', 't06', 't07', 't08', 't09', 'qty_dc',
        'part_code', 'part_no', 'no_assy',
        'barcode_mesin', 'barcode_navigasi', 'barcode_process', 'barcode_process_2', 'barcode_shikake', 'barcode_twist',
        'qrcode_drawing', 'qrcode_ej_a', 'qrcode_ej_b', 'qrcode_mesin',
        'cct_code_2', 'cct_no_2', 'cust_no_2', 'kind_2', 'size_2', 'col_2', 'cl_2', 'barcode_mesin_2',
        'shikake_code', 'to_store', 'released_note', 'image_path',
    ];

    /** Kolom master_shikake yang tercetak di tiket, dengan nama kolom di baris print. */
    public const SHIKAKE_FIELDS = [
        'process'       => 'process',
        'conveyor'      => 'shikake_conveyor',
        'machine'       => 'machine',
        'family'        => 'family',
        'sequence'      => 'sequence',
        'image_path'    => 'image_path',
        'released_note' => 'released_note',
    ];

    /** Tabel detail per proses shikake. Baris pertama (id terkecil) yang dipakai tiket. */
    private const SHIKAKE_DETAIL_TABLES = [
        'BONDER'    => 'master_shikake_bonder',
        'JOINT'     => 'master_shikake_joint',
        'SHIELD'    => 'master_shikake_shield',
        'DBL CRIMP' => 'master_shikake_dbl_crimp',
        'TWIST'     => 'master_shikake_twist',
    ];

    /** Kolom detail yang tidak ikut disalin: identitas dan jejak perubahan. */
    private const DETAIL_SKIP = ['id', 'master_shikake_id', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'deleted_by'];

    /**
     * Salinan untuk sekumpulan circuit di satu conveyor. Salinan yang isinya sudah ada
     * dipakai ulang.
     *
     * @param  array<int, int>  $masterCircuitIds
     * @return array<int, int>  master_circuit_id => snapshot id
     */
    public function circuitSnapshots(array $masterCircuitIds, int $conveyorId): array
    {
        $ids = array_values(array_unique(array_map('intval', $masterCircuitIds)));

        if ($ids === []) {
            return [];
        }

        $conveyor = DB::table('master_conveyor')->where('id', $conveyorId)->first(['conveyor', 'master_area_id']);

        $circuits = DB::table('master_circuit')
            ->whereIn('id', $ids)
            ->get(array_merge(['id', 'carline'], self::CIRCUIT_FIELDS));

        $carlineNames = $this->carlineNames($circuits->pluck('carline')->filter()->unique()->values()->all(), $conveyor->master_area_id ?? null);

        $data = [];

        foreach ($circuits as $circuit) {
            $isi = [];

            foreach (self::CIRCUIT_FIELDS as $field) {
                $isi[$field] = $circuit->{$field};
            }

            $isi['conveyor']     = $conveyor->conveyor ?? null;
            $isi['carline_name'] = $carlineNames[$circuit->carline] ?? null;

            $data[(int) $circuit->id] = $isi;
        }

        return $this->simpan('kanban_snapshot_circuit', 'master_circuit_id', $data);
    }

    /**
     * Salinan untuk sekumpulan shikake di satu conveyor.
     *
     * @param  array<int, int>  $masterShikakeIds
     * @return array<int, int>  master_shikake_id => snapshot id
     */
    public function shikakeSnapshots(array $masterShikakeIds, int $conveyorId): array
    {
        $ids = array_values(array_unique(array_map('intval', $masterShikakeIds)));

        if ($ids === []) {
            return [];
        }

        $conveyorName = DB::table('master_conveyor')->where('id', $conveyorId)->value('conveyor');

        $shikakes = DB::table('master_shikake')
            ->whereIn('id', $ids)
            ->get(array_merge(['id'], array_keys(self::SHIKAKE_FIELDS)));

        $details = [];

        foreach (self::SHIKAKE_DETAIL_TABLES as $process => $table) {
            $details[$process] = DB::table($table)
                ->whereIn('master_shikake_id', $ids)
                ->orderBy('id')
                ->get()
                ->groupBy('master_shikake_id')
                ->map(fn ($rows) => $rows->first());
        }

        $data = [];

        foreach ($shikakes as $shikake) {
            $isi = [];

            foreach (self::SHIKAKE_FIELDS as $column => $field) {
                $isi[$field] = $shikake->{$column};
            }

            $isi['conveyor'] = $conveyorName;

            // Nomor identitas yang dicari print lewat join ke setiap tabel detail.
            $first = fn (string $process, string $column) => optional($details[$process]->get($shikake->id))->{$column};
            $isi['bonder_no']            = $first('BONDER', 'bonder_no');
            $isi['joint_bonder_no']      = $first('JOINT', 'bonder_no');
            $isi['shield_no']            = $first('SHIELD', 'shield_no');
            $isi['dbl_crimp_drawing_no'] = $first('DBL CRIMP', 'drawing_no');

            $detail = isset($details[$shikake->process]) ? $details[$shikake->process]->get($shikake->id) : null;
            $isi['details'] = $detail
                ? array_diff_key((array) $detail, array_flip(self::DETAIL_SKIP))
                : null;

            $data[(int) $shikake->id] = $isi;
        }

        return $this->simpan('kanban_snapshot_shikake', 'master_shikake_id', $data);
    }

    /**
     * Timpakan salinan ke baris circuit yang punya snapshot_id. Hanya kolom yang ada di
     * baris itu yang ditimpa, jadi bisa dipakai untuk tiket maupun tabel daftar.
     *
     * @param  iterable<object>  $rows
     */
    public function overlayCircuits(iterable $rows): void
    {
        $this->overlay('kanban_snapshot_circuit', $rows, function (object $row, array $isi) {
            foreach ($isi as $field => $value) {
                if (property_exists($row, $field)) {
                    $row->{$field} = $value;
                }
            }
        });
    }

    /**
     * Timpakan salinan ke baris shikake yang punya snapshot_id. Bila baris sudah memuat
     * `details` (tiket), detail proses ikut diganti dengan salinannya.
     *
     * @param  iterable<object>  $rows
     */
    public function overlayShikakes(iterable $rows): void
    {
        $this->overlay('kanban_snapshot_shikake', $rows, function (object $row, array $isi) {
            foreach ($isi as $field => $value) {
                if ($field === 'details') {
                    continue;
                }

                if (property_exists($row, $field)) {
                    $row->{$field} = $value;
                }
            }

            if (property_exists($row, 'details')) {
                $row->details = $isi['details'] !== null ? (object) $isi['details'] : null;
            }

            // Tabel daftar menghitung identifier dengan COALESCE di SQL; samakan.
            if (property_exists($row, 'identifier')) {
                $row->identifier = $isi['bonder_no'] ?? $isi['joint_bonder_no'] ?? $isi['shield_no']
                    ?? $isi['dbl_crimp_drawing_no'] ?? '-';
            }
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $data  master id => isi
     * @return array<int, int>  master id => snapshot id
     */
    private function simpan(string $table, string $key, array $data): array
    {
        if ($data === []) {
            return [];
        }

        $rows = [];
        $hashes = [];
        $now = now();

        foreach ($data as $masterId => $isi) {
            $json = json_encode($isi, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $hash = hash('sha256', $json);

            $hashes[$masterId] = $hash;
            $rows[] = [$key => $masterId, 'hash' => $hash, 'data' => $json, 'created_at' => $now];
        }

        // insertOrIgnore: dua generate yang berjalan bersamaan boleh membuat salinan yang
        // sama; yang kedua cukup memakai baris yang pertama.
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table($table)->insertOrIgnore($chunk);
        }

        $ids = [];

        DB::table($table)
            ->whereIn($key, array_keys($hashes))
            ->whereIn('hash', array_values($hashes))
            ->get(['id', $key, 'hash'])
            ->each(function ($row) use (&$ids, $hashes, $key) {
                if (($hashes[$row->{$key}] ?? null) === $row->hash) {
                    $ids[(int) $row->{$key}] = (int) $row->id;
                }
            });

        return $ids;
    }

    private function overlay(string $table, iterable $rows, callable $apply): void
    {
        $byId = [];

        foreach ($rows as $row) {
            if (!empty($row->snapshot_id)) {
                $byId[(int) $row->snapshot_id][] = $row;
            }
        }

        if ($byId === []) {
            return;
        }

        foreach (array_chunk(array_keys($byId), 500) as $chunk) {
            foreach (DB::table($table)->whereIn('id', $chunk)->get(['id', 'data']) as $snapshot) {
                $isi = json_decode($snapshot->data, true);

                if (!is_array($isi)) {
                    continue;
                }

                foreach ($byId[(int) $snapshot->id] as $row) {
                    $apply($row, $isi);
                }
            }
        }
    }

    /**
     * Nama carline per kode, mendahulukan carline di area conveyor — sama dengan
     * subquery carline_name di query print.
     *
     * @param  array<int, string>  $codes
     * @return array<string, string>
     */
    private function carlineNames(array $codes, $areaId): array
    {
        if ($codes === []) {
            return [];
        }

        $names = [];

        DB::table('master_carline')
            ->whereIn('code', $codes)
            ->whereNull('deleted_at')
            ->orderByRaw('(area_id = ?) DESC', [$areaId])
            ->orderBy('id')
            ->get(['code', 'name'])
            ->each(function ($row) use (&$names) {
                $names[$row->code] ??= $row->name;
            });

        return $names;
    }
}
