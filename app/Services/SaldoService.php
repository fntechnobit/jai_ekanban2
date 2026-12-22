<?php

namespace App\Services;

use App\Models\AssySchedule;
use App\Models\GenerateDraft;
use App\Models\MasterConveyor;
use App\Services\Schedule\CoSequence;
use App\Services\Schedule\DayScheduleBuilder;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Saldo SIREP per conveyor × assy untuk generate per CO.
 *
 *   masuk  = qty listing SIREP (listing_stage) dalam batas data
 *   keluar = qty baris assy_schedule yang terkunci, dihubungkan lewat listing_id —
 *            hasil generate per CO maupun verifikasi lama
 *   saldo  = masuk − keluar
 *
 * Tidak disimpan sebagai angka: dihitung per baris listing, sehingga generate bisa
 * mengambil qty FIFO dari listing tertua dan relasi listing_id tetap utuh. Sisa satu
 * baris bisa minus bila SIREP mengurangi qty listing sesudah di-generate; saldo assy
 * ikut minus dan halaman menampilkannya sebagai peringatan.
 */
class SaldoService
{
    /** Batas data: listing lebih tua dari ini tidak dihitung (ikut diarsipkan). */
    public const BULAN_DATA = 3;

    public function __construct(private readonly DayScheduleBuilder $dayBuilder)
    {
    }

    /**
     * Tanggal listing paling awal yang dihitung untuk conveyor ini: sejak conveyor
     * pindah ke generate per CO, dan tidak lebih tua dari batas data.
     */
    public function fromDate(MasterConveyor $conveyor): string
    {
        $batas = Carbon::today()->subMonthsNoOverflow(self::BULAN_DATA);
        $sejak = $conveyor->generate_mode_since ? Carbon::parse($conveyor->generate_mode_since)->startOfDay() : $batas;

        return $sejak->max($batas)->format('Y-m-d');
    }

    /**
     * Baris listing beserta sisanya, urut FIFO (tanggal, seq SIREP, id SIREP).
     *
     * @return Collection<int, object{id:int,assy:string,assycode:string,date:string,qty:int,keluar:int,sisa:int,seq:int,plt:int|null,mode:int|null,snp:int|null,snpa:int|null,is_overtime:int}>
     */
    public function listings(MasterConveyor $conveyor, ?string $from = null, ?string $to = null): Collection
    {
        $from ??= $this->fromDate($conveyor);

        $rows = $this->dayBuilder->listingQuery()
            ->reorder()
            ->where('conveyor', $conveyor->conveyor)
            ->where('listing_date_time', '>=', $from . ' 00:00:00')
            ->when($to, fn ($q) => $q->where('listing_date_time', '<=', $to . ' 23:59:59'))
            ->orderBy('listing_date_time')
            ->orderBy('seq')
            ->orderBy('id_listing')
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'id_listing', 'listing_date_time', 'assycode', 'assy', 'qty', 'seq', 'plt', 'mode', 'snp', 'snpa', 'is_overtime']);

        $keluar = $this->keluarPerListing($rows->pluck('id')->all());

        return $rows->map(function ($l) use ($keluar) {
            $out = (int) ($keluar[$l->id] ?? 0);

            return (object) [
                'id'          => (int) $l->id,
                'assy'        => (string) $l->assy,
                'assycode'    => (string) $l->assycode,
                // Kolom DATETIME dibaca sebagai teks 'Y-m-d H:i:s'; tanpa Carbon per baris.
                'date'        => substr((string) $l->listing_date_time, 0, 10),
                'qty'         => (int) $l->qty,
                'keluar'      => $out,
                'sisa'        => (int) $l->qty - $out,
                'seq'         => (int) $l->seq,
                'plt'         => $l->plt,
                'mode'        => $l->mode,
                'snp'         => $l->snp,
                'snpa'        => $l->snpa,
                'is_overtime' => (int) $l->is_overtime,
            ];
        })->values();
    }

    /**
     * Qty yang sudah keluar per listing_id: baris jadwal yang terkunci.
     *
     * @param  array<int, int>  $listingIds
     * @return array<int, int>
     */
    public function keluarPerListing(array $listingIds): array
    {
        $hasil = [];

        foreach (array_chunk($listingIds, 1000) as $ids) {
            AssySchedule::whereIn('listing_id', $ids)
                ->where('is_lock', '!=', 0)
                ->groupBy('listing_id')
                ->selectRaw('listing_id, SUM(qty) AS keluar')
                ->pluck('keluar', 'listing_id')
                ->each(function ($qty, $id) use (&$hasil) {
                    $hasil[(int) $id] = (int) $qty;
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
     * Demand penuh dan penanda lembur SIREP per tanggal, untuk CoSequence.
     *
     * @return array<string, array{demand:int, sirep_overtime:bool}>
     */
    public function days(Collection $listings): array
    {
        $hari = [];
        foreach ($listings as $l) {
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
