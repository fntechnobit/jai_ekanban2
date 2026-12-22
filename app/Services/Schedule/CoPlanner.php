<?php

namespace App\Services\Schedule;

/**
 * Saran pembagian saldo ke CO rakit satu conveyor (generate per CO). Murni, tanpa database.
 *
 * Saran tidak disimpan; dihitung ulang setiap halaman dibuka dari:
 *   - urutan CO beserta kapasitasnya (CoSequence),
 *   - sisa tiap baris listing sesudah dikurangi yang sudah di-generate (SaldoService),
 *   - isian manual (generate_draft),
 *   - CO yang sudah di-generate atau jam rakitnya sudah lewat.
 *
 * Aturannya sama dengan penyusun jadwal lama (DayScheduleBuilder::allocate) bila tidak
 * ada sisa dari hari sebelumnya: listing diambil FIFO (tanggal, seq SIREP, id) dan
 * dituang ke CO berurutan sampai kapasitasnya penuh. Bedanya:
 *
 *   - listing hari sebelumnya yang belum keluar ikut, dan diambil lebih dulu;
 *   - listing hanya boleh dipakai mulai tanggalnya sendiri (tidak ditarik maju
 *     otomatis; menarik maju dilakukan admin lewat isian manual);
 *   - CO yang sudah di-generate, sudah diisi manual, atau jam rakitnya lewat tidak
 *     diisi; sisanya pindah ke CO, shift, atau hari berikutnya;
 *   - isian manual memakai saldo assy itu lebih dulu, dari listing tertua.
 *
 * Listing: ['id' => int, 'assy' => string, 'date' => 'Y-m-d', 'qty' => int sisa], urut FIFO.
 */
class CoPlanner
{
    /**
     * @param  array<int, array{key:string,date:string,shift:int,cutoff:int,cap:int}>  $urutan
     * @param  array<int, array{id:int,assy:string,date:string,qty:int}>  $listings  urut FIFO
     * @param  array<string, array<string,int>>  $drafts   key slot => [assy => qty]
     * @param  array<string, bool>               $tertutup key slot yang tidak diisi saran
     *                                                     (sudah di-generate atau jam rakit lewat)
     * @return array{
     *   slots: array<string, array<int, array{listing_id:int,assy:string,date:string,qty:int}>>,
     *   drafts: array<string, array<int, array{listing_id:int|null,assy:string,date:string|null,qty:int}>>,
     *   sisa: array<int, array{listing_id:int,assy:string,date:string,qty:int}>
     * }
     */
    public function plan(array $urutan, array $listings, array $drafts = [], array $tertutup = []): array
    {
        // Sisa minus (SIREP mengurangi qty sesudah di-generate) berarti assy itu sudah terlanjur
        // keluar: ditutup dari listing tertua assy yang sama, supaya jumlah saran tidak melebihi
        // saldo dan generate tidak menolaknya.
        $minus = [];
        foreach ($listings as $l) {
            if ((int) $l['qty'] < 0) {
                $minus[(string) $l['assy']] = ($minus[(string) $l['assy']] ?? 0) - (int) $l['qty'];
            }
        }

        $pool = [];
        foreach (array_values($listings) as $l) {
            $qty    = max(0, (int) $l['qty']);
            $tutup  = min($qty, $minus[(string) $l['assy']] ?? 0);
            if ($tutup > 0) {
                $minus[(string) $l['assy']] -= $tutup;
            }
            $pool[] = [
                'id'   => (int) $l['id'],
                'assy' => (string) $l['assy'],
                'date' => (string) $l['date'],
                'qty'  => $qty - $tutup,
            ];
        }

        // 1. Isian manual lebih dulu, dari listing tertua assy itu (tanggal berapa pun:
        //    menarik assy dari hari lain memang lewat isian manual).
        $hasilDraft = [];
        $urutKey = array_column($urutan, 'key');
        $draftKeys = array_keys($drafts);
        usort($draftKeys, function ($a, $b) use ($urutKey) {
            $ia = array_search($a, $urutKey, true);
            $ib = array_search($b, $urutKey, true);
            return ($ia === false ? PHP_INT_MAX : $ia) <=> ($ib === false ? PHP_INT_MAX : $ib) ?: strcmp($a, $b);
        });

        foreach ($draftKeys as $key) {
            $hasilDraft[$key] = [];
            foreach ($drafts[$key] as $assy => $qty) {
                $butuh = max(0, (int) $qty);
                foreach ($pool as &$l) {
                    if ($butuh <= 0) {
                        break;
                    }
                    if ($l['assy'] !== (string) $assy || $l['qty'] <= 0) {
                        continue;
                    }
                    $ambil = min($l['qty'], $butuh);
                    $hasilDraft[$key][] = ['listing_id' => $l['id'], 'assy' => (string) $assy, 'date' => $l['date'], 'qty' => $ambil];
                    $l['qty'] -= $ambil;
                    $butuh -= $ambil;
                }
                unset($l);

                // Melebihi saldo: tetap ditampilkan supaya terlihat, generate akan menolaknya.
                if ($butuh > 0 || (int) $qty === 0) {
                    $hasilDraft[$key][] = ['listing_id' => null, 'assy' => (string) $assy, 'date' => null, 'qty' => $butuh];
                }
            }
        }

        // 2. Saran: CO berurutan, listing FIFO yang tanggalnya sudah sampai.
        $hasil = [];
        foreach ($urutan as $slot) {
            $key = $slot['key'];
            if (isset($drafts[$key]) || !empty($tertutup[$key])) {
                continue;
            }

            $sisaKap = max(0, (int) $slot['cap']);
            $isi = [];
            foreach ($pool as &$l) {
                if ($sisaKap <= 0) {
                    break;
                }
                if ($l['qty'] <= 0 || $l['date'] > $slot['date']) {
                    continue;
                }
                $ambil = min($l['qty'], $sisaKap);
                $isi[] = ['listing_id' => $l['id'], 'assy' => $l['assy'], 'date' => $l['date'], 'qty' => $ambil];
                $l['qty'] -= $ambil;
                $sisaKap -= $ambil;
            }
            unset($l);

            if ($isi !== []) {
                $hasil[$key] = $isi;
            }
        }

        $sisa = [];
        foreach ($pool as $l) {
            if ($l['qty'] > 0) {
                $sisa[] = ['listing_id' => $l['id'], 'assy' => $l['assy'], 'date' => $l['date'], 'qty' => $l['qty']];
            }
        }

        return ['slots' => $hasil, 'drafts' => $hasilDraft, 'sisa' => $sisa];
    }

    /**
     * Ringkas baris per listing menjadi qty per assy (urutan kemunculan pertama).
     *
     * @param  array<int, array{assy:string,qty:int}>  $rows
     * @return array<string, int>
     */
    public static function perAssy(array $rows): array
    {
        $hasil = [];
        foreach ($rows as $r) {
            $hasil[$r['assy']] = ($hasil[$r['assy']] ?? 0) + (int) $r['qty'];
        }

        return $hasil;
    }
}
