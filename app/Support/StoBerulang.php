<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mengenali file STO yang isinya sudah pernah disimpan.
 *
 * Import STO menambah (Addition) atau mengurangi (Defect) balance, jadi file yang sama disimpan
 * dua kali menggandakan qty-nya. AB8-EXT 18-12-2026: 20 circuit masuk dua kali, +2.825 pcs semu
 * sampai di-reset tiga hari kemudian. Hanya memperingatkan: hasil STO yang sama bisa saja sah.
 */
final class StoBerulang
{
    private const HARI = 7;

    /** Baris berurutan dari awal file yang sudah tersimpan: import sebelumnya terhenti di tengah. */
    private const AWALAN = 20;

    /**
     * @param  string  $mutasi  addition | defect
     * @param  string  $jenis   circuit | shikake
     * @param  array<int, array<string, mixed>>  $baris  baris file yang cocok (kolom master dan qty)
     * @return array{0: array<int, array<string, mixed>>, 1: array{jumlah: int, total: int, waktu: string}|null}
     *         baris dengan penanda "sudah", dan ringkasan bila perlu diperingatkan
     */
    public static function tandai(string $mutasi, string $jenis, int $conveyorId, array $baris): array
    {
        $kolom     = "master_{$jenis}_id";
        $tersimpan = $baris === [] ? [] : self::masihBerlaku($mutasi, $jenis, $kolom, $conveyorId);

        $waktu = [];
        foreach ($baris as $i => $b) {
            $lama = $tersimpan["{$b[$kolom]}:{$b['qty']}"] ?? null;
            $baris[$i]['sudah'] = $lama !== null;
            if ($lama !== null) {
                $waktu[] = $lama;
            }
        }
        $awalan = array_search(false, array_column($baris, 'sudah'), true);
        $awalan = $awalan === false ? count($baris) : $awalan;

        // Dua STO yang berbeda memang bisa punya qty yang sama di sebagian circuit. Di data September–
        // Desember 2026 yang sah paling banyak 36%, sedangkan file yang diulang 67–100%.
        $perlu = $waktu !== [] && (count($waktu) * 2 >= count($baris) || $awalan >= self::AWALAN);

        return [$baris, $perlu ? [
            'jumlah' => count($waktu),
            'total'  => count($baris),
            'waktu'  => Carbon::parse(max($waktu))->format('d-m-Y H:i'),
        ] : null];
    }

    /**
     * Import STO yang tersimpan beberapa hari terakhir dan pengaruhnya masih ada di balance:
     * "master:qty" => waktu simpan. Yang balance-nya sudah di-reset sesudahnya tidak ikut; terlihat
     * dari balance sekarang yang lebih kecil daripada hasil penjumlahan mutasi sesudah import itu.
     *
     * @return array<string, string>
     */
    private static function masihBerlaku(string $mutasi, string $jenis, string $kolom, int $conveyorId): array
    {
        $log = DB::table("{$mutasi}_log_{$jenis}")
            ->where('conveyor_id', $conveyorId)
            ->where('created_at', '>=', now()->subDays(self::HARI))
            ->where('reason', 'like', 'Import STO%')
            ->orderBy('id')
            ->get(['id', "{$kolom} as master", "qty_{$mutasi} as qty", 'balance_after', 'created_at']);
        if ($log->isEmpty()) {
            return [];
        }

        $sejak  = $log->min('created_at');
        $sisa   = DB::table("kanban_balance_{$jenis}")->where('conveyor_id', $conveyorId)->pluck('sisa', $kolom);
        $ambil  = fn (string $tabel) => DB::table($tabel)->where('conveyor_id', $conveyorId)->where('created_at', '>=', $sejak);
        $mutasiSesudah = [
            ...$ambil("addition_log_{$jenis}")->get([DB::raw("'addition' as t"), 'id', "{$kolom} as master", 'qty_addition as n', 'created_at']),
            ...$ambil("defect_log_{$jenis}")->get([DB::raw("'defect' as t"), 'id', "{$kolom} as master", DB::raw('-qty_defect as n'), 'created_at']),
            ...$ambil('kanban_generation_log')->where('item_type', $jenis)->get([DB::raw("'ledger' as t"), 'id', 'master_id as master', 'delta as n', 'created_at']),
        ];
        $perMaster = collect($mutasiSesudah)->groupBy('master');

        $hasil = [];
        foreach ($log as $l) {
            $seharusnya = (int) $l->balance_after + (int) $perMaster->get($l->master, collect())
                ->filter(fn ($m) => $m->t === $mutasi ? $m->id > $l->id : $m->created_at > $l->created_at)
                ->sum('n');
            if ((int) ($sisa[$l->master] ?? 0) >= $seharusnya) {
                $hasil["{$l->master}:{$l->qty}"] = $l->created_at;
            }
        }

        return $hasil;
    }
}
