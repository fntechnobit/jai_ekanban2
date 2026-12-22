<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Penanda "kanban ini sedang dicetak dari layar X" (tabel cetak_berjalan).
 *
 * Status printed baru disimpan SESUDAH tiket dikirim ke printer. Di antaranya (beberapa detik
 * sampai beberapa menit untuk satu batch) kanban masih tercatat belum print, sehingga:
 * - unverify atau batal generate dari PC lain menghapusnya: kertasnya keluar, tetapi barcode-nya
 *   sudah tidak ada di database dan circuit yang sama terbit lagi dengan nomor baru;
 * - layar lain mencetak kanban yang sama: tiketnya keluar dua kali (672 kanban di Desember 2026).
 *
 * Penanda dibuat saat layar meminta izin cetak, dihapus sesudah status printed tersimpan, dan
 * kedaluwarsa sendiri bila layarnya ditutup di tengah jalan.
 *
 * Sengaja tidak memakai cache. Cache database tidak pernah membuang baris kedaluwarsa, dan tidak
 * bisa dibaca sebagai nilai terbaru dari dalam transaksi unverify.
 */
final class PrintBerjalan
{
    /** Lebih lama dari batch print terpanjang yang pernah terukur (±5 menit). */
    public const MENIT = 15;

    private const TABEL = 'cetak_berjalan';

    /**
     * Catat izin cetak layar ini. Bila sebagian kanbannya sedang dicetak dari layar lain, tidak ada
     * yang dicatat dan keterangannya dikembalikan; $paksa mengambil alih.
     *
     * Panggil SEBELUM memeriksa kanbannya masih ada: bila unverify sedang berjalan, penulisan ini
     * menunggu sampai selesai, sehingga kanban yang dihapusnya pasti terlihat hilang.
     *
     * @param  string  $jenis  circuit | shikake
     * @param  array<int, string>  $groupIds  "assy_schedule_id-master_id"
     * @return array{jumlah: int, sejak: string}|null  null = boleh dicetak
     */
    public static function mulai(string $jenis, array $groupIds, string $layar, bool $paksa = false): ?array
    {
        $kini = now();
        $jumlah = 0;
        $sejak = null;

        try {
            foreach (self::potong($jenis, $groupIds) as $potong) {
                $grup = array_keys($potong);

                // Satu baris per kanban, jadi hanya satu layar yang memilikinya walau dua layar
                // meminta pada saat yang sama.
                retry(3, function () use ($potong, $grup, $layar, $paksa, $kini) {
                    // Baris yang sudah ada tidak diubah (grup = grup). Bukan insertOrIgnore: kunci
                    // bersamanya membuat beberapa PC saling menunggu.
                    DB::table(self::TABEL)->upsert(array_map(
                        fn (string $g) => ['grup' => $g, 'assy_schedule_id' => $potong[$g], 'layar' => $layar, 'mulai' => $kini], $grup
                    ), ['grup'], ['grup']);
                    DB::table(self::TABEL)->whereIn('grup', $grup)
                        ->when(!$paksa, fn ($q) => $q->where(fn ($w) => $w->where('layar', $layar)
                            ->orWhere('mulai', '<', $kini->copy()->subMinutes(self::MENIT))))
                        ->update(['layar' => $layar, 'mulai' => $kini]);
                }, 50);

                $lain = DB::table(self::TABEL)->whereIn('grup', $grup)->where('layar', '!=', $layar)
                    ->selectRaw('COUNT(*) AS n, MIN(mulai) AS mulai')->first();
                if ($lain->n > 0) {
                    $jumlah += (int) $lain->n;
                    $sejak = $sejak ? min($sejak, $lain->mulai) : $lain->mulai;
                }
            }

            if ($jumlah > 0) {
                self::lepas($jenis, $groupIds, $layar);
            }
            if (random_int(1, 50) === 1) {
                DB::table(self::TABEL)->where('mulai', '<', $kini->copy()->subDay())->delete();
            }
        } catch (\Throwable $e) {
            // Hanya pengaman tambahan: gangguan di sini tidak boleh menghentikan print.
            report($e);

            return null;
        }

        return $jumlah > 0 ? ['jumlah' => $jumlah, 'sejak' => Carbon::parse($sejak)->format('H:i')] : null;
    }

    /**
     * Hapus penanda: $layar diisi = batal sebelum ada tiket yang dikirim (hanya milik layar itu),
     * null = status printed sudah tersimpan.
     */
    public static function lepas(string $jenis, array $groupIds, ?string $layar = null): void
    {
        try {
            foreach (self::potong($jenis, $groupIds) as $potong) {
                retry(3, fn () => DB::table(self::TABEL)->whereIn('grup', array_keys($potong))
                    ->when($layar !== null, fn ($q) => $q->where('layar', $layar))->delete(), 50);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Jam mulai cetak bila ada jadwal di daftar ini yang sedang dicetak, atau null.
     *
     * $kunci = true membaca nilai terbaru (bukan snapshot transaksi) dan menahan izin cetak baru
     * sampai transaksi selesai. Pakai tepat sebelum commit supaya PC lain tidak ikut menunggu lama.
     *
     * @param  iterable<int, int>  $scheduleIds
     */
    public static function sejak(iterable $scheduleIds, bool $kunci = false): ?string
    {
        $terakhir = null;

        foreach (collect($scheduleIds)->map(fn ($id) => (int) $id)->unique()->sort()->chunk(500) as $potong) {
            $mulai = DB::table(self::TABEL)
                ->whereIn('assy_schedule_id', $potong->values()->all())
                ->when($kunci, fn ($q) => $q->sharedLock())
                ->max('mulai');
            $terakhir = max($terakhir, $mulai);
        }

        $terakhir = $terakhir ? Carbon::parse($terakhir) : null;

        return $terakhir?->gt(now()->subMinutes(self::MENIT)) ? $terakhir->format('H:i') : null;
    }

    /**
     * Kunci tabel => assy_schedule_id, urut kunci. Banyak PC menulis baris yang sama pada saat
     * bersamaan; tanpa urutan yang sama mereka saling mengunci (deadlock) dan izin cetaknya gagal.
     *
     * @return array<int, array<string, int>>
     */
    private static function potong(string $jenis, array $groupIds): array
    {
        $kunci = [];
        foreach (GrupKanban::potong($groupIds) as $pasangan) {
            foreach ($pasangan as $grup => [$jadwal]) {
                if ($jadwal > 0) {
                    $kunci["{$jenis}-{$grup}"] = $jadwal;
                }
            }
        }
        ksort($kunci, SORT_STRING);

        return array_chunk($kunci, 500, true);
    }
}
