<?php

namespace App\Services;

use App\Models\AssySchedule;
use App\Models\AssyScheduleCircuit;
use App\Models\AssyScheduleShikake;
use App\Models\KanbanGeneration;
use App\Models\MasterConveyor;
use App\Services\Schedule\CoPlanner;
use App\Services\Schedule\CoSequence;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Data halaman Generate Kanban: tab jadwal print satu tanggal dan baris CV di tiap tab.
 *
 * Tidak menulis apa pun. Per conveyor per CO dihitung dari:
 *   - urutan CO (CoSequence) dan saldo listing (SaldoService),
 *   - baris jadwal terkunci = yang sudah keluar (hasil generate),
 *   - isian manual dan saran pembagian (CoPlanner) = yang belum di-generate.
 *
 * Satu baris = satu CV × satu CO rakit, ditaruh di tab jadwal print-nya: CO 2 langkah
 * sebelumnya di urutan CV itu sendiri. Dua CO pertama urutan ada di tab "Awal".
 */
class GenerateKanbanPageService
{
    /** Tanggal print yang masih ditawarkan ke belakang dari hari ini. */
    private const HARI_KE_BELAKANG = 3;

    private const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    public function __construct(
        private readonly SaldoService $saldo,
        private readonly CoSequence $sequence,
        private readonly CoPlanner $planner,
    ) {
    }

    /** Conveyor generate per CO yang boleh dilihat user ini (batas area tetap berlaku). */
    public function conveyors(): Collection
    {
        return MasterConveyor::with('area:id,area')
            ->where('generate_mode', MasterConveyor::MODE_PER_CO)
            ->active()
            ->orderBy('conveyor')
            ->get(['id', 'conveyor', 'master_area_id', 'capacity', 'overtime_capacity', 'shift_start', 'generate_mode', 'generate_mode_since', 'is_active']);
    }

    /**
     * @param  string|null  $date  tanggal print Y-m-d; null = tanggal CO yang sedang berjalan
     */
    public function data(?string $date, bool $isAdmin, ?CarbonImmutable $now = null): array
    {
        $now     = $now ?? CarbonImmutable::now();
        $jalan   = $this->slotBerjalan($now);
        $date    = $date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null;
        // Tanggal default belum diketahui sebelum urutan dihitung; baris terkunci dibaca
        // mulai tanggal CO berjalan, yang tidak pernah lebih lambat dari tanggal default.
        $states  = $this->conveyors()->map(fn (MasterConveyor $cv) => $this->state($cv, $now, min($date ?? $jalan['date'], $jalan['date'])));

        $tanggal = $this->tanggalTersedia($states, $now);
        if (!$date) {
            $date = in_array($jalan['date'], $tanggal, true) ? $jalan['date'] : ($tanggal[0] ?? $now->format('Y-m-d'));
        }
        if (!in_array($date, $tanggal, true)) {
            $tanggal[] = $date;
            sort($tanggal);
        }

        $rows = [];
        foreach ($states as $state) {
            foreach ($this->rows($state, $date, $isAdmin, $now) as $row) {
                $rows[] = $row;
            }
        }

        usort($rows, fn ($a, $b) => strcmp($a['cv'], $b['cv']) ?: strcmp($a['slot']['start_at'], $b['slot']['start_at']));

        $tabs = [];
        if (array_filter($rows, fn ($r) => $r['tab'] === 'awal')) {
            $tabs[] = ['key' => 'awal', 'shift' => 1, 'cutoff' => 0, 'label' => 'Awal', 'start' => '', 'end' => '',
                'now' => false, 'ended' => true, 'date' => $date];
        }
        foreach ([1, 2] as $shift) {
            foreach ([1, 2, 3, 4, 5] as $co) {
                $mulai   = CoSequence::startsAt($date, $shift, $co);
                $selesai = CoSequence::endsAt($date, $shift, $co);
                $tabs[]  = [
                    'key'    => CoSequence::key($date, $shift, $co),
                    'date'   => $date,
                    'shift'  => $shift,
                    'cutoff' => $co,
                    'label'  => 'S' . $shift . ' CO' . $co,
                    'start'  => $mulai->format('H.i'),
                    'end'    => $selesai->format('H.i'),
                    'now'    => $mulai->lte($now) && $selesai->gt($now),
                    'ended'  => $selesai->lte($now),
                ];
            }
        }

        $areas = $states->map(fn ($s) => $s['cv']->area?->area)->filter()->unique()->sort()->values();

        return [
            'date'       => $date,
            'date_label' => $this->labelTanggal($date),
            'dates'      => array_map(fn ($d) => ['value' => $d, 'label' => $this->labelTanggal($d)], $tanggal),
            'now'        => [
                'time'  => $now->format('d-m-Y H:i'),
                'key'   => $jalan['key'],
                'label' => $jalan['key'] ? sprintf('S%d CO%d, %s', $jalan['shift'], $jalan['cutoff'], $this->labelTanggal($jalan['date'])) : null,
            ],
            'tabs'       => $tabs,
            'rows'       => $rows,
            'conveyors'  => $states->map(fn ($s) => [
                'id'   => $s['cv']->id,
                'name' => $s['cv']->conveyor,
                'area' => $s['cv']->area?->area ?? '-',
            ])->values(),
            'areas'      => $areas,
            'is_admin'   => $isAdmin,
        ];
    }

    /**
     * Isi popup tambah assy: assy CV ini yang belum ada di baris CO tersebut, dengan
     * jadwal SIREP-nya per tanggal dan qty yang masih bisa dipakai.
     */
    public function assyOptions(int $conveyorId, string $key, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $cv  = $this->conveyors()->firstWhere('id', $conveyorId);

        if (!$cv) {
            return ['success' => false, 'message' => 'Conveyor tidak ditemukan atau tidak memakai Generate Kanban.'];
        }

        $state = $this->state($cv, $now, min(explode('|', $key)[0], $this->slotBerjalan($now)['date']));
        $slot  = CoSequence::find($state['urutan'], $key);

        if (!$slot) {
            return ['success' => false, 'message' => 'CO ini tidak ada di urutan CO ' . $cv->conveyor . '.'];
        }

        $diBaris = array_keys($this->barisAssy($state, $key));
        $hariIni = $now->format('Y-m-d');
        $hasil   = [];

        foreach ($this->assyAktif($state, $hariIni) as $assy) {
            if (in_array($assy, $diBaris, true)) {
                continue;
            }

            $jadwal = [];
            $total = $keluar = 0;
            foreach ($state['listings'] as $l) {
                if ($l->assy !== $assy || ($l->sisa === 0 && $l->date < $hariIni)) {
                    continue;
                }
                // Saldo pindahan (sisa listing yang sudah diarsip) punya baris sendiri.
                $k = $l->pindahan_id ? 'pindahan-' . $l->pindahan_id : $l->date;
                $jadwal[$k] ??= [
                    'date'  => $l->date,
                    'label' => $l->pindahan_id ? 'Saldo pindahan s/d ' . $this->labelTanggal($l->date) : $this->labelTanggal($l->date),
                    'qty'   => 0,
                    'sisa'  => 0,
                ];
                $jadwal[$k]['qty']  += $l->qty;
                $jadwal[$k]['sisa'] += $l->sisa;
                $total  += $l->qty;
                $keluar += $l->keluar;
            }

            $boleh = max(0, $this->saldo->available($state['saldo'], $state['drafts'], $key, $assy));

            $hasil[] = [
                'assy'      => $assy,
                'jadwal'    => array_values($jadwal),
                'total'     => $total,
                'keluar'    => $keluar,
                'available' => $boleh,
                'saran'     => $this->saranTambah($state, $key, $assy, $boleh),
            ];
        }

        return [
            'success' => true,
            'data'    => [
                'conveyor' => $cv->conveyor,
                'slot'     => $this->infoSlot($slot),
                'items'    => $hasil,
                // Isi CO sekarang: tambah assy menyimpan isian manual untuk seluruh CO.
                'current'  => $this->isianSekarang($state, $key),
            ],
        ];
    }

    // ── perhitungan per conveyor ─────────────────────────────────────────────

    /**
     * Semua yang diperlukan untuk satu conveyor: urutan CO, saldo, isian manual,
     * jadwal terkunci per CO, dan saran pembagian.
     *
     * @param  string  $sejak  baris terkunci dibaca mulai tanggal ini: cukup untuk baris
     *                         yang ditampilkan (rakit tidak lebih awal dari tanggal print)
     *                         dan untuk CO yang belum lewat. Saldo tetap dihitung dari
     *                         seluruh listing.
     */
    private function state(MasterConveyor $cv, CarbonImmutable $now, string $sejak): array
    {
        $from     = $this->saldo->fromDate($cv);
        $listings = $this->saldo->listings($cv, $from);
        $urutan   = $this->sequence->build(
            $this->saldo->days($listings),
            (int) $cv->capacity,
            $cv->overtime_capacity,
            (int) ($cv->shift_start ?? 1)
        );
        $drafts   = $this->saldo->drafts($cv->id, $from);

        $tanggalListing = $listings->pluck('date', 'id')->all();
        $keluar = [];
        AssySchedule::where('conveyor_id', $cv->id)
            ->where('schedule', '>=', max($from, $sejak))
            ->where('is_lock', '!=', 0)
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'schedule', 'shift', 'cutoff', 'assy', 'qty', 'listing_id', 'saldo_pindahan_id', 'generation_id'])
            ->each(function ($r) use (&$keluar, $tanggalListing) {
                $key = CoSequence::key(substr((string) $r->schedule, 0, 10), (int) $r->shift, (int) $r->cutoff);
                // Sumber saldo pindahan ada di daftar dengan id negatif (lihat SaldoService).
                $sumber = $r->saldo_pindahan_id ? -(int) $r->saldo_pindahan_id : $r->listing_id;
                $keluar[$key][] = [
                    'id'            => (int) $r->id,
                    'assy'          => (string) $r->assy,
                    'qty'           => (int) $r->qty,
                    'date'          => $tanggalListing[$sumber] ?? null,
                    'generation_id' => $r->generation_id ? (int) $r->generation_id : null,
                ];
            });

        // CO yang sudah berisi atau diisi manual tetapi hilang dari urutan (mis. CO5 sesudah
        // SIREP mengurangi qty) tetap ditampilkan di tempatnya supaya isinya terlihat.
        $urutan = $this->lengkapiUrutan($urutan, array_merge(array_keys($keluar), array_keys($drafts)));

        $tertutup = [];
        foreach ($urutan as $slot) {
            if (isset($keluar[$slot['key']]) || CoSequence::endsAt($slot['date'], $slot['shift'], $slot['cutoff'])->lte($now)) {
                $tertutup[$slot['key']] = true;
            }
        }

        $plan = $this->planner->plan(
            $urutan,
            $listings->map(fn ($l) => ['id' => $l->id, 'assy' => $l->assy, 'date' => $l->date, 'qty' => $l->sisa])->all(),
            $drafts,
            $tertutup
        );

        $terakhir = KanbanGeneration::where('conveyor_id', $cv->id)->orderByDesc('id')->first(['id', 'schedule_date', 'shift', 'cutoff']);

        $perAssy = [];
        foreach ($listings as $l) {
            $perAssy[$l->assy] ??= [0, 0];
            $perAssy[$l->assy][0] += $l->qty;
            $perAssy[$l->assy][1] += $l->keluar;
        }

        return [
            'cv'       => $cv,
            'listings' => $listings,
            'per_assy' => $perAssy,
            'urutan'   => $urutan,
            'drafts'   => $drafts,
            'saldo'    => $this->saldo->perAssy($listings),
            'keluar'   => $keluar,
            'plan'     => $plan,
            'terakhir' => $terakhir,
        ];
    }

    /**
     * Baris CV untuk tab-tab tanggal print $date.
     */
    private function rows(array $state, string $date, bool $isAdmin, CarbonImmutable $now): array
    {
        $cv     = $state['cv'];
        $urutan = array_values($state['urutan']);
        $pilih  = [];

        foreach ($urutan as $i => $slot) {
            $print = $i >= CoSequence::PRINT_AHEAD ? $urutan[$i - CoSequence::PRINT_AHEAD] : null;
            $tab   = $print ? $print['key'] : 'awal';
            if (($print ? $print['date'] : $slot['date']) === $date) {
                $pilih[] = [$slot, $tab, $print];
            }
        }

        if ($pilih === []) {
            return [];
        }

        $kanban  = $this->hitungKanban($state, array_map(fn ($p) => $p[0]['key'], $pilih));
        $hariIni = $now->format('Y-m-d');
        $aktif   = $this->assyAktif($state, $hariIni);
        $rows    = [];

        foreach ($pilih as [$slot, $tab, $print]) {
            $key     = $slot['key'];
            $ended   = CoSequence::endsAt($slot['date'], $slot['shift'], $slot['cutoff'])->lte($now);
            $isDraft = isset($state['drafts'][$key]);

            $keluar = [];
            foreach ($state['keluar'][$key] ?? [] as $r) {
                $keluar[$r['assy']] ??= ['assy' => $r['assy'], 'qty' => 0, 'dates' => []];
                $keluar[$r['assy']]['qty'] += $r['qty'];
                if ($r['date'] && $r['date'] !== $slot['date']) {
                    $keluar[$r['assy']]['dates'][$r['date']] = true;
                }
            }

            $pending = [];
            foreach ($this->isianBaris($state, $key) as $r) {
                $a = $r['assy'];
                $pending[$a] ??= ['assy' => $a, 'qty' => 0, 'dates' => []];
                $pending[$a]['qty'] += $r['qty'];
                if ($r['date'] && $r['date'] !== $slot['date']) {
                    $pending[$a]['dates'][$r['date']] = true;
                }
            }

            $warnings = [];
            foreach ($pending as $a => &$p) {
                $p['dates']  = array_map(fn ($d) => $this->tanggalPendek($d), array_keys($p['dates']));
                $p['saldo']  = (int) ($state['saldo'][$a] ?? 0);
                $p['batas']  = max(0, $this->saldo->available($state['saldo'], $state['drafts'], $key, $a));
                [$masuk, $out] = $this->masukKeluar($state, $a);
                $p['masuk']  = $masuk;
                $p['keluar'] = $out;
                if ($p['qty'] > $p['batas']) {
                    $warnings[] = "{$a} {$p['qty']} pcs melebihi saldo yang bisa dipakai ({$p['batas']}); generate akan ditolak";
                }
                if ($p['saldo'] < 0) {
                    $warnings[] = "Saldo {$a} minus {$p['saldo']}: SIREP mengurangi qty sesudah di-generate";
                }
            }
            unset($p);
            foreach ($keluar as &$g) {
                $g['dates'] = array_map(fn ($d) => $this->tanggalPendek($d), array_keys($g['dates']));
            }
            unset($g);

            $qtyKeluar  = array_sum(array_column($keluar, 'qty'));
            $qtyPending = array_sum(array_column($pending, 'qty'));
            $belum      = $qtyPending > 0;

            if ($belum && $qtyKeluar + $qtyPending > $slot['cap']) {
                $warnings[] = $slot['cutoff'] === 5
                    ? sprintf('CO5 %d pcs, jatah lembur %d', $qtyKeluar + $qtyPending, $slot['cap'])
                    : sprintf('CO ini %d pcs, kapasitas %d', $qtyKeluar + $qtyPending, $slot['cap']);
            }
            if (!$belum) {
                $warnings = [];
            }

            $k = $kanban[$key] ?? ['kc' => 0, 'ks' => 0, 'printed' => 0, 'per_gen' => []];
            $totalKanban = $k['kc'] + $k['ks'];
            $printEnded  = $print ? CoSequence::endsAt($print['date'], $print['shift'], $print['cutoff'])->lte($now) : true;

            $status = match (true) {
                $keluar && $belum                         => ['tam', 'Ada tambahan'],
                $keluar && $totalKanban === 0             => ['ok', 'Tertutup sisa lot'],
                $keluar && $k['printed'] === $totalKanban => ['ok', 'Printed'],
                $keluar && $k['printed'] > 0              => ['siap', 'Tambahan siap print'],
                (bool) $keluar                            => ['siap', 'Siap print'],
                !$belum                                   => ['wait', $isDraft ? 'Dipindah' : 'Kosong'],
                $ended                                    => ['late', 'Terlewat'],
                $printEnded                               => ['tam', 'Telat print'],
                default                                   => ['baru', 'Belum generate'],
            };

            $terakhir = $state['terakhir'];
            $batal = null;
            $batalInfo = null;
            if ($isAdmin && $terakhir
                && CoSequence::key($terakhir->schedule_date->format('Y-m-d'), (int) $terakhir->shift, (int) $terakhir->cutoff) === $key
                && ($k['per_gen'][$terakhir->id] ?? 0) === 0) {
                $batal = (int) $terakhir->id;

                // Isi generate terakhir saja: satu CO bisa berisi beberapa generate (Ada tambahan).
                $assyGen = [];
                foreach ($state['keluar'][$key] ?? [] as $r) {
                    if ($r['generation_id'] === $batal) {
                        $assyGen[$r['assy']] = ($assyGen[$r['assy']] ?? 0) + $r['qty'];
                    }
                }
                $batalInfo = [
                    'assy' => array_map(fn ($a, $q) => ['assy' => $a, 'qty' => $q], array_keys($assyGen), $assyGen),
                    'kc'   => (int) ($k['gen_kc'][$batal] ?? 0),
                    'ks'   => (int) ($k['gen_ks'][$batal] ?? 0),
                ];
            }

            $diBaris = array_unique(array_merge(array_keys($keluar), array_keys($pending)));

            $rows[] = [
                'tab'          => $tab,
                'cv_id'        => $cv->id,
                'cv'           => $cv->conveyor,
                'area'         => $cv->area?->area ?? '-',
                'slot'         => $this->infoSlot($slot) + ['other_day' => $slot['date'] !== $date],
                'generated'    => array_values($keluar),
                'pending'      => array_values($pending),
                'draft'        => $isDraft,
                'qty_keluar'   => $qtyKeluar,
                'qty_pending'  => $qtyPending,
                'kc'           => $k['kc'],
                'ks'           => $k['ks'],
                'printed'      => $k['printed'],
                'status'       => $status,
                'warnings'     => $warnings,
                'ended'        => $ended,
                'can_edit'     => $isAdmin && !$ended,
                'can_generate' => $isAdmin && !$ended && $belum,
                'batal_id'     => $batal,
                // Dikirim balik saat generate: menolak bila PC lain sudah mengubah conveyor ini.
                'gen_terakhir' => (int) ($terakhir->id ?? 0),
                'batal_info'   => $batalInfo,
                'addable'      => $isAdmin && !$ended ? count(array_diff($aktif, $diBaris)) : 0,
            ];
        }

        return $rows;
    }

    /** Isi CO yang belum di-generate: isian manual bila ada, selain itu saran. */
    private function isianBaris(array $state, string $key): array
    {
        if (isset($state['drafts'][$key])) {
            return $state['plan']['drafts'][$key] ?? [];
        }

        return $state['plan']['slots'][$key] ?? [];
    }

    /** @return array<string, int> assy => qty isi CO yang belum di-generate */
    private function isianSekarang(array $state, string $key): array
    {
        $hasil = [];
        foreach ($this->isianBaris($state, $key) as $r) {
            $hasil[$r['assy']] = ($hasil[$r['assy']] ?? 0) + (int) $r['qty'];
        }

        return $hasil;
    }

    /** @return array<string, true> assy yang sudah ada di baris CO ini */
    private function barisAssy(array $state, string $key): array
    {
        $hasil = [];
        foreach ($state['keluar'][$key] ?? [] as $r) {
            $hasil[$r['assy']] = true;
        }
        foreach ($this->isianBaris($state, $key) as $r) {
            $hasil[$r['assy']] = true;
        }

        return $hasil;
    }

    /** Assy conveyor ini yang masih punya saldo, atau listingnya hari ini ke depan. */
    private function assyAktif(array $state, string $hariIni): array
    {
        $hasil = [];
        foreach ($state['listings'] as $l) {
            if ($l->sisa !== 0 || $l->date >= $hariIni) {
                $hasil[$l->assy] = true;
            }
        }
        $hasil = array_keys($hasil);
        sort($hasil);

        return $hasil;
    }

    /** @return array{0:int,1:int} total masuk dari SIREP dan yang sudah keluar, untuk satu assy */
    private function masukKeluar(array $state, string $assy): array
    {
        return $state['per_assy'][$assy] ?? [0, 0];
    }

    /**
     * Qty awal assy yang ditambahkan ke CO $key: qty assy itu di saran CO berikutnya
     * (jadwalnya ditarik maju), atau saldo yang belum masuk saran mana pun, atau
     * seluruh saldo yang bisa dipakai.
     */
    private function saranTambah(array $state, string $key, string $assy, int $boleh): int
    {
        $lewat = false;
        foreach ($state['urutan'] as $slot) {
            if ($slot['key'] === $key) {
                $lewat = true;
                continue;
            }
            if (!$lewat || isset($state['drafts'][$slot['key']])) {
                continue;
            }
            $q = array_sum(array_map(fn ($r) => $r['assy'] === $assy ? (int) $r['qty'] : 0, $state['plan']['slots'][$slot['key']] ?? []));
            if ($q > 0) {
                return min($q, $boleh);
            }
        }

        $disaranLain = 0;
        foreach ($state['plan']['slots'] as $k => $isi) {
            if ($k !== $key && !isset($state['drafts'][$k])) {
                foreach ($isi as $r) {
                    $disaranLain += $r['assy'] === $assy ? (int) $r['qty'] : 0;
                }
            }
        }

        $bebas = $boleh - $disaranLain;

        return $bebas > 0 ? min($bebas, $boleh) : $boleh;
    }

    /**
     * Jumlah kanban per CO, yang sudah diprint, dan yang sudah diprint per generate.
     *
     * @param  array<int, string>  $keys
     * @return array<string, array{kc:int, ks:int, printed:int, per_gen:array<int,int>}>
     */
    private function hitungKanban(array $state, array $keys): array
    {
        $jadwal = [];
        foreach ($keys as $key) {
            foreach ($state['keluar'][$key] ?? [] as $r) {
                $jadwal[$r['id']] = [$key, $r['generation_id']];
            }
        }

        $hasil = [];
        foreach ($keys as $key) {
            $hasil[$key] = ['kc' => 0, 'ks' => 0, 'printed' => 0, 'per_gen' => []];
        }

        if ($jadwal === []) {
            return $hasil;
        }

        foreach ([[AssyScheduleCircuit::class, 'kc'], [AssyScheduleShikake::class, 'ks']] as [$model, $kolom]) {
            foreach (array_chunk(array_keys($jadwal), 1000) as $ids) {
                $model::whereIn('assy_schedule_id', $ids)
                    ->groupBy('assy_schedule_id')
                    ->selectRaw('assy_schedule_id, COUNT(*) AS n, SUM(CASE WHEN is_printed = 1 OR print_count > 0 THEN 1 ELSE 0 END) AS p')
                    ->get()
                    ->each(function ($r) use (&$hasil, $jadwal, $kolom) {
                        [$key, $gen] = $jadwal[(int) $r->assy_schedule_id];
                        $hasil[$key][$kolom]   += (int) $r->n;
                        $hasil[$key]['printed'] += (int) $r->p;
                        if ($gen) {
                            $hasil[$key]['per_gen'][$gen] = ($hasil[$key]['per_gen'][$gen] ?? 0) + (int) $r->p;
                            $hasil[$key]['gen_' . $kolom][$gen] = ($hasil[$key]['gen_' . $kolom][$gen] ?? 0) + (int) $r->n;
                        }
                    });
            }
        }

        return $hasil;
    }

    /**
     * Sisipkan CO yang punya isi tetapi tidak ada di urutan, menurut jam mulainya.
     */
    private function lengkapiUrutan(array $urutan, array $keys): array
    {
        $ada = array_flip(array_column($urutan, 'key'));
        $tambah = false;

        foreach (array_unique($keys) as $key) {
            if (isset($ada[$key])) {
                continue;
            }
            [$d, $s, $c] = explode('|', $key);
            $urutan[] = ['key' => $key, 'date' => $d, 'shift' => (int) $s, 'cutoff' => (int) $c, 'cap' => 0];
            $tambah = true;
        }

        if ($tambah) {
            usort($urutan, fn ($a, $b) => CoSequence::startsAt($a['date'], $a['shift'], $a['cutoff'])
                <=> CoSequence::startsAt($b['date'], $b['shift'], $b['cutoff']));
        }

        return array_values($urutan);
    }

    private function infoSlot(array $slot): array
    {
        $mulai = CoSequence::startsAt($slot['date'], $slot['shift'], $slot['cutoff']);

        return [
            'key'        => $slot['key'],
            'date'       => $slot['date'],
            'date_short' => $this->tanggalPendek($slot['date']),
            'date_label' => $this->labelTanggal($slot['date']),
            'shift'      => $slot['shift'],
            'cutoff'     => $slot['cutoff'],
            'cap'        => $slot['cap'],
            'start_at'   => $mulai->format('Y-m-d H:i'),
            'time'       => $mulai->format('H.i') . ' - ' . $mulai->addHours(CoSequence::CO_HOURS)->format('H.i'),
        ];
    }

    /**
     * CO yang sedang berjalan (jam pabrik). Di jeda antar shift (17.00–19.00 dan
     * 05.00–07.00 tanpa lembur) tidak ada CO yang berjalan; tanggalnya tetap tanggal shift.
     */
    private function slotBerjalan(CarbonImmutable $now): array
    {
        $tanggal = $now->hour < CoSequence::SHIFT_START_HOUR[1] ? $now->subDay()->format('Y-m-d') : $now->format('Y-m-d');

        foreach ([$tanggal, $now->format('Y-m-d')] as $d) {
            foreach ([1, 2] as $s) {
                foreach ([1, 2, 3, 4, 5] as $c) {
                    if (CoSequence::startsAt($d, $s, $c)->lte($now) && CoSequence::endsAt($d, $s, $c)->gt($now)) {
                        return ['key' => CoSequence::key($d, $s, $c), 'date' => $d, 'shift' => $s, 'cutoff' => $c];
                    }
                }
            }
        }

        return ['key' => null, 'date' => $tanggal, 'shift' => null, 'cutoff' => null];
    }

    /** Tanggal print yang punya baris, dari beberapa hari ke belakang sampai listing terakhir. */
    private function tanggalTersedia(Collection $states, CarbonImmutable $now): array
    {
        $batas = $now->subDays(self::HARI_KE_BELAKANG)->format('Y-m-d');
        $hasil = [];

        foreach ($states as $state) {
            $urutan = array_values($state['urutan']);
            foreach ($urutan as $i => $slot) {
                $d = $i >= CoSequence::PRINT_AHEAD ? $urutan[$i - CoSequence::PRINT_AHEAD]['date'] : $slot['date'];
                if ($d >= $batas) {
                    $hasil[$d] = true;
                }
            }
        }

        $hasil = array_keys($hasil);
        sort($hasil);

        return $hasil;
    }

    private function labelTanggal(string $date): string
    {
        $c = Carbon::parse($date);

        return self::HARI[$c->dayOfWeek] . ', ' . $c->format('d M Y');
    }

    private function tanggalPendek(string $date): string
    {
        return Carbon::parse($date)->format('d M');
    }
}
