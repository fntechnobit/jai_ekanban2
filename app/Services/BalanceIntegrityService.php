<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Pemeriksa keutuhan saldo kanban.
 *
 * Saldo (`sisa`) seharusnya selalu sama dengan saldo pembuka ditambah seluruh
 * mutasi yang tercatat sejak itu:
 *
 *     sisa = sisa_before baris ledger PERTAMA
 *          + Σ kanban_generation_log.delta
 *          + Σ addition.qty  −  Σ defect.qty     (dicatat sesudah ledger pertama)
 *
 * Titik awalnya sengaja diambil dari ledger, bukan dari nol: mutasi yang terjadi
 * sebelum ledger ada tidak punya jejak yang bisa diverifikasi, dan memasukkannya
 * hanya menghasilkan selisih palsu.
 *
 * Addition/defect dipilah menurut WAKTU PENCATATAN-nya, bukan tanggal bisnisnya:
 * stok awal yang di-import sebelum generate pertama sudah terkandung dalam
 * `sisa_before`, walaupun tanggal addition-nya sama dengan atau sesudah tanggal
 * jadwal yang di-generate.
 *
 * Bila tidak sama, ada mutasi yang terjadi tanpa jejak — misalnya reset saldo yang
 * tidak ikut membersihkan ledger, atau kanban terhapus tanpa pembalikan saldo.
 * Kelas ini hanya MEMBACA; penyelarasan dilakukan lewat repair() yang dipanggil
 * eksplisit.
 */
class BalanceIntegrityService
{
    /** @var array<string, array<string, string>> */
    private const SKEMA = [
        'circuit' => [
            'balance'  => 'kanban_balance_circuit',
            'key'      => 'master_circuit_id',
            'addition' => 'addition_log_circuit',
            'defect'   => 'defect_log_circuit',
            'master'   => 'master_circuit',
            'kanban'   => 'assy_schedule_circuit',
        ],
        'shikake' => [
            'balance'  => 'kanban_balance_shikake',
            'key'      => 'master_shikake_id',
            'addition' => 'addition_log_shikake',
            'defect'   => 'defect_log_shikake',
            'master'   => 'master_shikake',
            'kanban'   => 'assy_schedule_shikake',
        ],
    ];

    /**
     * Bandingkan saldo tersimpan dengan hasil penjumlahan mutasi.
     *
     * @param  string    $type        'circuit' atau 'shikake'
     * @param  int|null  $conveyorId  Batasi ke satu conveyor
     * @return array{
     *     type: string, diperiksa: int, menyimpang: int, selisih_total: int,
     *     baris: array<int, array<string, mixed>>
     * }
     */
    public function check(string $type, ?int $conveyorId = null): array
    {
        $s = self::SKEMA[$type] ?? throw new \InvalidArgumentException("Tipe tidak dikenal: {$type}");
        $key = $s['key'];

        $awal = $this->titikAwalSql($type);

        $filter = $conveyorId ? ' AND b.conveyor_id = ' . (int) $conveyorId : '';

        // Mutasi dijumlah per item lewat subquery berkorelasi (index conveyor/master), BUKAN
        // derived table ber-GROUP BY yang di-join ke titik awal: dengan statistik tabel
        // tertentu MariaDB memilih rencana LATERAL DERIVED (split materialization) untuk
        // derived table itu, dan hasilnya salah. Di salinan produksi 22-12-2026 addition
        // ribuan item terbaca 0 (4.281 item "menyimpang", seharusnya 1.657) dan 5x lebih
        // lambat; data yang sama dengan statistik lain memberi hasil benar.
        //
        // Index ledger ditetapkan: sesudah arsip menghapus sebagian besar ledger, statistiknya berbunyi
        // "0 baris" dan MariaDB memindai seluruh ledger untuk setiap item (di atas 5 menit).
        $rows = $this->tanpaSplit(fn () => DB::select("
            SELECT b.conveyor_id, mc.conveyor, b.{$key} AS master_id, b.sisa AS tersimpan,
                   aw.saldo_awal, aw.tgl_awal,
                   COALESCE((SELECT SUM(g.delta) FROM kanban_generation_log g FORCE INDEX (idx_generation_group)
                             WHERE g.conveyor_id = b.conveyor_id AND g.item_type = '{$type}'
                               AND g.master_id = b.{$key}), 0) AS dari_generate,
                   COALESCE((SELECT SUM(x.qty_addition) FROM {$s['addition']} x
                             WHERE x.conveyor_id = b.conveyor_id AND x.{$key} = b.{$key}
                               AND x.created_at > aw.dicatat_awal), 0) AS dari_addition,
                   COALESCE((SELECT SUM(x.qty_defect) FROM {$s['defect']} x
                             WHERE x.conveyor_id = b.conveyor_id AND x.{$key} = b.{$key}
                               AND x.created_at > aw.dicatat_awal), 0) AS dari_defect
            FROM {$s['balance']} b
            JOIN master_conveyor mc ON mc.id = b.conveyor_id
            LEFT JOIN {$awal} aw ON aw.conveyor_id = b.conveyor_id AND aw.master_id = b.{$key}
            WHERE 1 = 1 {$filter}
            ORDER BY mc.conveyor, b.{$key}
        "));

        $baris = [];
        $menyimpang = 0;
        $selisih = 0;
        $diperiksa = 0;
        $tanpaLedger = 0;

        foreach ($rows as $r) {
            // Item yang belum pernah masuk ledger tidak punya dasar pembanding.
            if ($r->tgl_awal === null) {
                $tanpaLedger++;
                continue;
            }

            $diperiksa++;

            $seharusnya = (int) $r->saldo_awal + (int) $r->dari_generate
                        + (int) $r->dari_addition - (int) $r->dari_defect;
            $beda = (int) $r->tersimpan - $seharusnya;

            if ($beda === 0) {
                continue;
            }

            $menyimpang++;
            $selisih += $beda;

            $baris[] = [
                'conveyor_id'   => (int) $r->conveyor_id,
                'conveyor'      => $r->conveyor,
                'master_id'     => (int) $r->master_id,
                'tersimpan'     => (int) $r->tersimpan,
                'seharusnya'    => $seharusnya,
                'selisih'       => $beda,
                'saldo_awal'    => (int) $r->saldo_awal,
                'sejak'         => $r->tgl_awal,
                'dari_generate' => (int) $r->dari_generate,
                'dari_addition' => (int) $r->dari_addition,
                'dari_defect'   => (int) $r->dari_defect,
            ];
        }

        return [
            'type'          => $type,
            'diperiksa'     => $diperiksa,
            'tanpa_ledger'  => $tanpaLedger,
            'menyimpang'    => $menyimpang,
            'selisih_total' => $selisih,
            'baris'         => $baris,
        ];
    }

    /**
     * Titik putus carry-over: `sisa_before` sebuah generate tidak sama dengan
     * `sisa_after` generate sebelumnya untuk item yang sama.
     *
     * Ini melengkapi check(): check() melihat total, sedangkan ini menunjukkan
     * KAPAN saldo terputus sehingga penyebabnya dapat ditelusuri.
     *
     * @return array<int, array<string, mixed>>
     */
    public function carryOverBreaks(string $type, ?int $conveyorId = null, int $limit = 100): array
    {
        $s = self::SKEMA[$type] ?? throw new \InvalidArgumentException("Tipe tidak dikenal: {$type}");

        $filter = $conveyorId ? 'AND g.conveyor_id = ' . (int) $conveyorId : '';

        $rows = DB::select("
            SELECT * FROM (
                SELECT x.*,
                       LAG(x.sisa_after)    OVER w AS after_sebelumnya,
                       LAG(x.schedule_date) OVER w AS tgl_sebelumnya
                FROM (SELECT g.conveyor_id, mc.conveyor, g.master_id, g.schedule_date, g.shift,
                             g.cutoff, g.generation_id, g.sisa_before, g.sisa_after,
                             " . self::kunciUrut('g.') . " AS urut
                      FROM kanban_generation_log g
                      JOIN master_conveyor mc ON mc.id = g.conveyor_id
                      WHERE g.item_type = ? {$filter}) x
                WINDOW w AS (PARTITION BY x.conveyor_id, x.master_id ORDER BY x.urut)
            ) t
            WHERE after_sebelumnya IS NOT NULL AND sisa_before <> after_sebelumnya
            ORDER BY schedule_date DESC, conveyor, master_id
            LIMIT {$limit}
        ", [$type]);

        return array_map(fn ($r) => (array) $r, $rows);
    }

    /**
     * Titik awal perbandingan per item (subquery: conveyor_id, master_id, tgl_awal,
     * saldo_awal, dicatat_awal).
     *
     * Biasanya baris ledger PERTAMA tiap item: `sisa_before`-nya diperlakukan sebagai saldo
     * pembuka yang sudah benar. Mutasi yang dicatat sebelum `sisa_before` itu diambil
     * (updated_at baris tsb — record() memakai updateOrCreate) sudah terkandung di dalamnya,
     * jadi tidak dihitung lagi.
     *
     * Sesudah arsip 1 bulan, item yang ledger lamanya diarsip memakai saldo_pembuka_arsip:
     * titik awal asalnya ditambah semua mutasi yang diarsip (ArsipService). Baris ledger
     * pertama yang tersisa tidak bisa dipakai, karena ledger bisa dibuat tidak berurutan
     * (jadwal 1 Des di-generate ulang 7 Des sesudah jadwal 7 Des di-generate 4 Des).
     */
    public function titikAwalSql(string $type): string
    {
        $ledger = "SELECT l.conveyor_id, l.master_id, l.schedule_date AS tgl_awal, l.sisa_before AS saldo_awal,
                         l.updated_at AS dicatat_awal
                  FROM kanban_generation_log l
                  JOIN (SELECT conveyor_id, master_id, MIN(" . self::kunciUrut('') . ") AS k
                        FROM kanban_generation_log WHERE item_type = '{$type}'
                        GROUP BY conveyor_id, master_id) m
                    ON m.conveyor_id = l.conveyor_id AND m.master_id = l.master_id
                   AND m.k = " . self::kunciUrut('l.') . "
                  WHERE l.item_type = '{$type}'";

        if (!self::adaPembuka()) {
            return "({$ledger})";
        }

        return "(SELECT p.conveyor_id, p.master_id, p.tgl_awal, p.saldo_awal, p.dicatat_awal
                 FROM saldo_pembuka_arsip p WHERE p.item_type = '{$type}'
                 UNION ALL
                 {$ledger}
                   AND NOT EXISTS (SELECT 1 FROM saldo_pembuka_arsip p
                                   WHERE p.item_type = '{$type}' AND p.conveyor_id = l.conveyor_id AND p.master_id = l.master_id))";
    }

    /**
     * Jalankan query yang memakai titikAwalSql() dengan split materialization MariaDB
     * dimatikan di sesi ini, lalu dikembalikan. Titik awal memuat derived table ber-GROUP BY
     * yang di-join lagi; rencana LATERAL DERIVED untuk bentuk seperti itu pernah memberi hasil
     * salah (lihat check()), dan rencana mana yang dipakai bergantung pada statistik tabel.
     * Saldo pembuka arsip disimpan permanen, jadi tidak boleh bergantung pada pilihan itu.
     *
     * @template T
     * @param  callable(): T  $query
     * @return T
     */
    public function tanpaSplit(callable $query): mixed
    {
        $aktif = str_contains((string) (DB::selectOne('SELECT @@SESSION.optimizer_switch AS s')->s ?? ''), 'split_materialized=on');
        if (!$aktif) {
            return $query();
        }

        DB::statement("SET SESSION optimizer_switch = 'split_materialized=off'");
        try {
            return $query();
        } finally {
            DB::statement("SET SESSION optimizer_switch = 'split_materialized=on'");
        }
    }

    /** Tabel saldo_pembuka_arsip ada (migration arsip sudah dijalankan). */
    private static function adaPembuka(): bool
    {
        static $ada = null;

        return $ada ??= \Illuminate\Support\Facades\Schema::hasTable('saldo_pembuka_arsip');
    }

    /**
     * Urutan carry-over ledger satu item.
     *
     * Verifikasi lama: satu baris per shift, urut tanggal lalu shift. Generate per CO:
     * beberapa baris per shift, urut id karena sisa lot berpindah menurut urutan klik
     * generate, bukan urutan CO rakit (generate sebagian, batal, assy ditarik maju).
     * Baris generate per CO selalu sesudah baris verifikasi conveyor yang sama.
     */
    private static function kunciUrut(string $p): string
    {
        // Dalam bentuk teks supaya bisa dipakai di MIN(). Di carryOverBreaks kunci ini
        // dihitung di subquery dulu: MariaDB menolak ekspresi di ORDER BY window bila
        // query itu juga memakai JOIN dan ORDER BY luar (error 1140).
        return "IF({$p}generation_id IS NULL, "
            . "CONCAT('0-', {$p}schedule_date, '-', LPAD({$p}shift, 2, '0'), '-', LPAD({$p}id, 12, '0')), "
            . "CONCAT('1-', LPAD({$p}id, 12, '0')))";
    }

    /**
     * Barcode yang dipakai lebih dari satu kali oleh circuit atau shikake yang SAMA — tanda nomor urut
     * pernah di-reset. Barcode yang sama di conveyor atau store lain bukan masalah: formatnya
     * (KanbanBarcode, mengikuti aplikasi STO) memang tidak memuat keduanya.
     */
    public function duplicateBarcodes(string $type, int $limit = 20): array
    {
        $s = self::SKEMA[$type] ?? throw new \InvalidArgumentException("Tipe tidak dikenal: {$type}");

        // Barcode kembar dicari lewat index-nya dulu, baru dipisah per master. Mengelompokkan seluruh
        // tabel per barcode + master mengurutkan semua kanban di disk (1,5 juta baris: 2 x 30 detik).
        $rows = $this->tanpaSplit(fn () => DB::select("
            SELECT x.*, COUNT(*) OVER () AS total
            FROM (SELECT k.barcode_kanban, COUNT(*) AS jumlah, MIN(k.release_date) AS pertama, MAX(k.release_date) AS terakhir
                  FROM (SELECT barcode_kanban FROM {$s['kanban']} GROUP BY barcode_kanban HAVING COUNT(*) > 1) d
                  STRAIGHT_JOIN {$s['kanban']} k ON k.barcode_kanban = d.barcode_kanban
                  GROUP BY k.barcode_kanban, k.{$s['key']}
                  HAVING COUNT(*) > 1) x
            ORDER BY x.jumlah DESC
            LIMIT " . (int) $limit));

        return [
            'total'  => (int) ($rows[0]->total ?? 0),
            'contoh' => array_map(fn ($r) => array_diff_key((array) $r, ['total' => 0]), $rows),
        ];
    }

    /**
     * Selaraskan saldo tersimpan ke hasil penjumlahan mutasinya. Nomor urut tidak disentuh.
     *
     * Item yang titik awalnya diragukan (titikAwalRagu) dilewati: hitungannya sendiri yang keliru.
     * Conveyor dikunci selama perbaikan, jadi verifikasi, addition, dan defect menunggu.
     *
     * @param  bool  $hanyaLebih  hanya turunkan saldo yang lebih besar dari mutasinya (stok semu yang
     *                            membuat kanban dicetak kurang); saldo tidak pernah dinaikkan
     * @return array{diperbaiki:int, selisih_total:int, diragukan:int}
     */
    public function repair(string $type, ?int $conveyorId = null, bool $hanyaLebih = false): array
    {
        $s = self::SKEMA[$type];

        return DB::transaction(function () use ($type, $s, $conveyorId, $hanyaLebih) {
            DB::table('master_conveyor')->when($conveyorId, fn ($q) => $q->where('id', $conveyorId))->orderBy('id')->lockForUpdate()->pluck('id');

            $ragu   = $this->titikAwalRagu($type, $conveyorId);
            $sesuai = array_filter($this->check($type, $conveyorId)['baris'], fn ($b) => !$hanyaLebih || $b['selisih'] > 0);
            $baris  = array_filter($sesuai, fn ($b) => !isset($ragu["{$b['conveyor_id']}|{$b['master_id']}"]));

            foreach ($baris as $b) {
                DB::table($s['balance'])
                    ->where('conveyor_id', $b['conveyor_id'])
                    ->where($s['key'], $b['master_id'])
                    ->update(['sisa' => $b['seharusnya'], 'updated_at' => now()]);
            }

            return [
                'diperbaiki'    => count($baris),
                'selisih_total' => (int) array_sum(array_column($baris, 'selisih')),
                'diragukan'     => count($sesuai) - count($baris),
            ];
        });
    }

    /**
     * Item yang baris ledger pertamanya (menurut tanggal jadwal) dibuat SESUDAH baris lain: tanggal
     * awal diverifikasi belakangan. sisa_before-nya sudah memuat mutasi tanggal sesudahnya, sehingga
     * mutasi itu terhitung dua kali dan item ini tampak menyimpang padahal saldonya benar.
     *
     * @return array<string, true>  kunci "conveyor_id|master_id"
     */
    public function titikAwalRagu(string $type, ?int $conveyorId = null): array
    {
        $filter = $conveyorId ? ' AND conveyor_id = ' . (int) $conveyorId : '';
        $rows = $this->tanpaSplit(fn () => DB::select("
            SELECT l.conveyor_id, l.master_id
            FROM kanban_generation_log l
            JOIN (SELECT conveyor_id, master_id, MIN(" . self::kunciUrut('') . ") AS k, MIN(id) AS paling_awal
                  FROM kanban_generation_log WHERE item_type = '{$type}'{$filter}
                  GROUP BY conveyor_id, master_id) m
              ON m.conveyor_id = l.conveyor_id AND m.master_id = l.master_id AND m.k = " . self::kunciUrut('l.') . "
            WHERE l.item_type = '{$type}' AND l.id <> m.paling_awal
              AND NOT EXISTS (SELECT 1 FROM saldo_pembuka_arsip p
                              WHERE p.item_type = l.item_type AND p.conveyor_id = l.conveyor_id AND p.master_id = l.master_id)
            UNION ALL
            SELECT conveyor_id, master_id FROM saldo_pembuka_arsip
            WHERE item_type = '{$type}' AND titik_ragu = 1{$filter}
        "));

        $hasil = [];
        foreach ($rows as $r) {
            $hasil["{$r->conveyor_id}|{$r->master_id}"] = true;
        }

        return $hasil;
    }
}
