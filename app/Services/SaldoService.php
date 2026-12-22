<?php

namespace App\Services;

use App\Models\AssySchedule;
use App\Models\GenerateDraft;
use App\Models\ListingStage;
use App\Models\MasterConveyor;
use App\Models\SaldoPindahan;
use App\Services\Schedule\CoSequence;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Saldo SIREP per conveyor × assy untuk generate per CO.
 *
 *   masuk  = saldo pindahan + qty listing SIREP (listing_stage) sejak conveyor pindah mode
 *   keluar = qty baris assy_schedule yang terkunci, dihubungkan lewat listing_id atau
 *            saldo_pindahan_id — hasil generate per CO maupun verifikasi lama
 *   saldo  = masuk − keluar
 *
 * Tidak disimpan sebagai angka: dihitung per sumber (baris listing atau saldo pindahan),
 * sehingga generate bisa mengambil qty FIFO dari sumber tertua dan relasinya tetap utuh.
 * Sisa satu sumber bisa minus bila SIREP mengurangi qty listing sesudah di-generate;
 * saldo assy ikut minus dan halaman menampilkannya sebagai peringatan.
 *
 * Saldo tidak hangus karena umur. Data lebih dari 1 bulan diarsip (ArsipService), dan
 * sisa saldo listing yang diarsip dibawa sebagai saldo pindahan: sumber paling tua di
 * FIFO, bukan permintaan pada tanggal tertentu (tidak ikut days()).
 */
class SaldoService
{
    /**
     * Tanggal listing paling awal yang dihitung untuk conveyor ini: sejak conveyor pindah
     * ke generate per CO. Listing sebelum itu milik verifikasi lama. Jumlah data dibatasi
     * oleh arsip, bukan oleh umur.
     */
    public function fromDate(MasterConveyor $conveyor): string
    {
        return $conveyor->generate_mode_since
            ? Carbon::parse($conveyor->generate_mode_since)->format('Y-m-d')
            : '2000-01-01';
    }

    /**
     * Sumber saldo beserta sisanya, urut FIFO: saldo pindahan lebih dulu (paling tua),
     * lalu listing (tanggal, seq SIREP, id SIREP).
     *
     * Saldo pindahan memakai id negatif (−id saldo_pindahan) supaya tidak bentrok dengan
     * id listing, pindahan_id terisi, dan date = sehari sebelum batas arsipnya.
     *
     * @return Collection<int, object{id:int,pindahan_id:int|null,assy:string,assycode:string,date:string,qty:int,keluar:int,sisa:int,seq:int,plt:int|null,mode:int|null,snp:int|null,snpa:int|null,is_overtime:int}>
     */
    public function listings(MasterConveyor $conveyor, ?string $from = null, ?string $to = null): Collection
    {
        $from ??= $this->fromDate($conveyor);

        // Syaratnya sama dengan penyusun jadwal lama (DayScheduleBuilder::listingQuery), kecuali
        // qty 0 ikut dibaca: listing yang qty-nya dinolkan atau dibatalkan SIREP sesudah
        // di-generate tetap menyimpan qty yang sudah keluar.
        $rows = ListingStage::query()
            ->whereNotNull('assycode')->where('assycode', '!=', '')
            ->whereNotNull('assy')->where('assy', '!=', '')
            ->where('conveyor', $conveyor->conveyor)
            ->where('listing_date_time', '>=', $from . ' 00:00:00')
            ->when($to, fn ($q) => $q->where('listing_date_time', '<=', $to . ' 23:59:59'))
            ->orderBy('listing_date_time')
            ->orderBy('seq')
            ->orderBy('id_listing')
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'id_listing', 'listing_date_time', 'assycode', 'assy', 'carline', 'qty', 'seq', 'plt', 'mode', 'snp', 'snpa', 'is_overtime']);

        $keluar = $this->keluarPerListing($rows->pluck('id')->all());

        $listing = $rows->flatMap(function ($l) use ($keluar) {
            $out     = $keluar[$l->id] ?? [];
            $sendiri = (int) ($out[trim((string) $l->assy)]['qty'] ?? 0);
            $qty     = max(0, (int) $l->qty);
            $sumber  = fn (string $assy, string $assycode, int $qty, int $out) => (object) [
                'id'          => (int) $l->id,
                'pindahan_id' => null,
                'assy'        => $assy,
                'assycode'    => $assycode,
                'carline'     => $l->carline,
                // Kolom DATETIME dibaca sebagai teks 'Y-m-d H:i:s'; tanpa Carbon per baris.
                'date'        => substr((string) $l->listing_date_time, 0, 10),
                'qty'         => $qty,
                'keluar'      => $out,
                'sisa'        => $qty - $out,
                'seq'         => (int) $l->seq,
                'plt'         => $l->plt,
                'mode'        => $l->mode,
                'snp'         => $l->snp,
                'snpa'        => $l->snpa,
                'is_overtime' => (int) $l->is_overtime,
            ];

            $hasil = $qty > 0 || $sendiri !== 0 ? [$sumber((string) $l->assy, (string) $l->assycode, $qty, $sendiri)] : [];

            // SIREP mengganti assy listing ini sesudah di-generate: yang sudah keluar milik assy
            // LAMA (saldonya minus), dan assy baru tetap butuh penuh.
            foreach ($out as $assy => $o) {
                if ((string) $assy !== trim((string) $l->assy) && $o['qty'] !== 0) {
                    $hasil[] = $sumber((string) $assy, $o['assycode'], 0, $o['qty']);
                }
            }

            return $hasil;
        });

        return $this->pindahan($conveyor)->concat($listing)->values();
    }

    /**
     * Saldo pindahan conveyor ini sebagai sumber saldo, urut FIFO (batas arsip, id).
     * Saldo pindahan dari arsip sebelum conveyor (terakhir kali) pindah ke per CO tidak
     * dihitung: sumbernya milik masa verifikasi lama, sama seperti listing-nya.
     */
    private function pindahan(MasterConveyor $conveyor): Collection
    {
        $sejak = $conveyor->generate_mode_since ? Carbon::parse($conveyor->generate_mode_since)->format('Y-m-d') : null;

        $rows = SaldoPindahan::where('conveyor_id', $conveyor->id)
            ->when($sejak, fn ($q) => $q->where('batas_tanggal', '>', $sejak))
            ->orderBy('batas_tanggal')
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'assy', 'assycode', 'carline', 'seq', 'plt', 'mode', 'snp', 'snpa', 'qty', 'batas_tanggal']);

        $keluar = $this->keluarPerPindahan($rows->pluck('id')->all());

        return $rows->map(function ($p) use ($keluar) {
            $out = (int) ($keluar[$p->id] ?? 0);

            return (object) [
                'id'          => -(int) $p->id,
                'pindahan_id' => (int) $p->id,
                'assy'        => (string) $p->assy,
                'assycode'    => (string) $p->assycode,
                'carline'     => $p->carline,
                'date'        => Carbon::parse($p->batas_tanggal)->subDay()->format('Y-m-d'),
                'qty'         => (int) $p->qty,
                'keluar'      => $out,
                'sisa'        => (int) $p->qty - $out,
                'seq'         => (int) $p->seq,
                'plt'         => $p->plt,
                'mode'        => $p->mode,
                'snp'         => $p->snp,
                'snpa'        => $p->snpa,
                'is_overtime' => 0,
            ];
        });
    }

    /**
     * Qty yang sudah keluar per saldo_pindahan_id: baris jadwal yang terkunci.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    public function keluarPerPindahan(array $ids): array
    {
        $hasil = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            AssySchedule::whereIn('saldo_pindahan_id', $chunk)
                ->where('is_lock', '!=', 0)
                ->groupBy('saldo_pindahan_id')
                ->selectRaw('saldo_pindahan_id, SUM(qty) AS keluar')
                ->pluck('keluar', 'saldo_pindahan_id')
                ->each(function ($qty, $id) use (&$hasil) {
                    $hasil[(int) $id] = (int) $qty;
                });
        }

        return $hasil;
    }

    /**
     * Qty yang sudah keluar per listing_id dan assy: baris jadwal yang terkunci. Assy dibaca dari
     * jadwalnya, bukan dari listing, karena SIREP bisa mengganti assy listing sesudah di-generate.
     *
     * @param  array<int, int>  $listingIds
     * @return array<int, array<string, array{qty:int, assycode:string}>>
     */
    public function keluarPerListing(array $listingIds): array
    {
        $hasil = [];

        foreach (array_chunk(array_values(array_unique($listingIds)), 1000) as $ids) {
            AssySchedule::whereIn('listing_id', $ids)
                ->where('is_lock', '!=', 0)
                ->groupBy('listing_id', 'assy')
                ->selectRaw('listing_id, assy, MAX(assycode) AS assycode, SUM(qty) AS keluar')
                ->toBase()
                ->get()
                ->each(function ($r) use (&$hasil) {
                    $hasil[(int) $r->listing_id][trim((string) $r->assy)] = ['qty' => (int) $r->keluar, 'assycode' => (string) $r->assycode];
                });
        }

        return $hasil;
    }

    /**
     * Saldo per assy (boleh minus).
     *
     * @return array<string, int>
     */
    public function perAssy(Collection $listings): array
    {
        $hasil = [];
        foreach ($listings as $l) {
            $hasil[$l->assy] = ($hasil[$l->assy] ?? 0) + $l->sisa;
        }

        return $hasil;
    }

    /**
     * Demand penuh dan penanda lembur SIREP per tanggal, untuk CoSequence. Saldo pindahan
     * tidak ikut: itu sisa dari listing yang sudah diarsip, bukan permintaan pada tanggal
     * tertentu, jadi tidak boleh menambah hari atau CO di urutan.
     *
     * @return array<string, array{demand:int, sirep_overtime:bool}>
     */
    public function days(Collection $listings): array
    {
        $hari = [];
        foreach ($listings as $l) {
            if (!empty($l->pindahan_id)) {
                continue;
            }
            $hari[$l->date] ??= ['demand' => 0, 'sirep_overtime' => false];
            $hari[$l->date]['demand'] += $l->qty;
            $hari[$l->date]['sirep_overtime'] = $hari[$l->date]['sirep_overtime'] || $l->is_overtime === 1;
        }
        ksort($hari);

        return $hari;
    }

    /**
     * Isian manual per slot CO yang jam rakitnya belum lewat.
     *
     * Isian CO yang sudah lewat tidak dihitung lagi: CO itu tidak bisa di-generate,
     * jadi qty-nya kembali ke saldo dan masuk saran CO berikutnya, sama seperti saran
     * yang tidak sempat di-generate. Barisnya dibiarkan sampai diarsipkan.
     *
     * @return array<string, array<string, int>>  key slot => [assy => qty]
     */
    public function drafts(int $conveyorId, ?string $from = null): array
    {
        $hasil    = [];
        $sekarang = now();

        GenerateDraft::where('conveyor_id', $conveyorId)
            ->where('schedule_date', '>=', $from ?? Carbon::yesterday()->format('Y-m-d'))
            ->orderBy('id')
            ->get()
            ->each(function (GenerateDraft $d) use (&$hasil, $sekarang) {
                $tanggal = $d->schedule_date->format('Y-m-d');
                if (CoSequence::endsAt($tanggal, $d->shift, $d->cutoff)->lte($sekarang)) {
                    return;
                }
                $hasil[CoSequence::key($tanggal, $d->shift, $d->cutoff)][$d->assy] = (int) $d->qty;
            });

        return $hasil;
    }

    /**
     * Qty yang boleh dipakai satu assy di satu CO: saldo dikurangi isian manual assy itu
     * di CO lain. Generate tidak boleh melebihi angka ini.
     */
    public function available(array $saldoPerAssy, array $drafts, string $slotKey, string $assy): int
    {
        $dipesan = 0;
        foreach ($drafts as $key => $isi) {
            if ($key !== $slotKey) {
                $dipesan += max(0, (int) ($isi[$assy] ?? 0));
            }
        }

        return (int) ($saldoPerAssy[$assy] ?? 0) - $dipesan;
    }

    /**
     * Ambil qty satu assy dari listing tertua yang masih bersisa.
     *
     * @return array<int, array{listing:object, qty:int}>
     */
    public function takeFifo(Collection $listings, string $assy, int $qty): array
    {
        $ambil = [];
        $butuh = $qty;

        foreach ($listings as $l) {
            if ($butuh <= 0) {
                break;
            }
            if ($l->assy !== $assy || $l->sisa <= 0) {
                continue;
            }
            $q = min($l->sisa, $butuh);
            $ambil[] = ['listing' => $l, 'qty' => $q];
            $l->sisa -= $q;
            $butuh -= $q;
        }

        if ($butuh > 0) {
            throw new \RuntimeException("Saldo {$assy} kurang {$butuh} pcs.");
        }

        return $ambil;
    }
}
