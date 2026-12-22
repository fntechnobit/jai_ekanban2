<?php

namespace App\Services;

use App\Models\AssyScheduleCircuit;
use Illuminate\Http\Request;
use App\Support\CutoffPrintRule;
use App\Support\GrupKanban;
use App\Support\SameDay;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class EkanbanCircuitService
{
    /**
     * Get circuit data for DataTable - Grouped by assy_schedule_id + master_circuit_id
     */
    public function getCircuitDataForTable(Request $request)
    {
        // Machine, type, and shift are mandatory. Type drives the machine list and
        // shift scopes the progressive (cut off by cut off) print rule, so without
        // all three the list stays empty instead of showing a mixed-scope result.
        if (!$this->hasRequiredFilters($request)) {
            return [
                'draw' => intval($request->input('draw', 1)),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => []
            ];
        }

        $query = $this->getBaseCircuitQuery();

        // Apply filters
        $this->applyFilters($query, $request);

        // Count before search
        $totalRecords = $this->countGroups($query);

        if ($request->filled('search.value')) {
            $searchValue = $request->input('search.value');
            $escapedSearch = '%' . addcslashes($searchValue, '%_') . '%';
            $query->havingRaw("(
                cct_no LIKE ?
                OR cct_code LIKE ?
                OR cct_code_2 LIKE ?
                OR to_store LIKE ?
                OR machine LIKE ?
                OR family LIKE ?
                OR barcodes LIKE ?
                OR shikake_code LIKE ?
            )", array_fill(0, 8, $escapedSearch));
        }

        // Tanpa pencarian hasilnya sama dengan $totalRecords - jangan hitung dua kali.
        $filteredRecords = $request->filled('search.value')
            ? $this->countGroups($query)
            : $totalRecords;

        // Order - column mapping matches DataTable column indices
        $columns = [
            null,                          // 0 - No (not orderable)
            'master_circuit.cct_no',       // 1 - Type / CCT
            'master_circuit.shikake_code', // 2 - Shikake
            'master_conveyor.conveyor',    // 3 - CV
            'master_circuit.family',       // 4 - Family
            'qty',                         // 5 - Qty (lot kanban saat generate)
            null,                          // 6 - Issue (not orderable)
            'master_circuit.sequence',     // 7 - Seq
            null,                          // 8 - Kanban (not orderable)
            'assy_schedule.shift',         // 9 - CutOff (shift + cutoff)
            null,                          // 10 - # (not orderable)
            null,                          // 11 - Action (not orderable)
        ];

        $hasOrder = false;
        $orderIndex = 0;
        while ($request->has("order.{$orderIndex}.column")) {
            $col = intval($request->input("order.{$orderIndex}.column"));
            $dir = $request->input("order.{$orderIndex}.dir", 'asc');

            if ($col == 9) {
                // Column 9 displays shift/cutoff combined, order by both
                $query->orderBy('assy_schedule.shift', $dir);
                $query->orderBy('cutoff', $dir);
                $hasOrder = true;
            } elseif ($col == 7) {
                // Column 7 is Seq - cast to numeric for proper sorting
                $query->orderBy(DB::raw('CAST(master_circuit.sequence AS UNSIGNED)'), $dir);
                $hasOrder = true;
            } elseif (isset($columns[$col]) && $columns[$col] !== null) {
                $query->orderBy($columns[$col], $dir);
                $hasOrder = true;
            }

            $orderIndex++;
        }

        if (!$hasOrder) {
            // Default: shift asc, cutoff asc, seq asc, tanggal asc, cv asc.
            // Filter tanggal berupa range, tetapi urutan tetap seq terkecil dulu;
            // tanggal hanya pemisah bila seq-nya sama.
            $query->orderBy('assy_schedule.shift', 'asc');
            $query->orderBy('cutoff', 'asc');
            $query->orderBy(DB::raw('CAST(master_circuit.sequence AS UNSIGNED)'), 'asc');
            $query->orderBy('assy_schedule.schedule', 'asc');
            $query->orderBy('master_conveyor.conveyor', 'asc');
        }

        // Pagination
        $start = $request->input('start', 0);
        $length = $request->input('length', 10);
        
        // Handle "Show All" case (length = -1)
        if ($length == -1) {
            $data = $query->get();
        } else {
            $data = $query->skip($start)->take($length)->get();
        }

        // Tampilkan isi kanban sesuai salinan master saat generate.
        app(KanbanSnapshotService::class)->overlayCircuits($data);

        // Tanggal + shift (di dalam filter) yang CO1/CO2-nya belum selesai diprint -
        // CO3 ke atas di tanggal/shift itu masih terkunci. Dihitung per tanggal +
        // shift, sama seperti guard server getCutoffOrderViolation().
        $gatedDates = $this->getGatedDates($request);

        // Area yang mematikan aturan urutan cut off: kanbannya selalu boleh diprint.
        $ruleOffSchedules = CutoffPrintRule::scheduleIdsWithRuleOff(collect($data)->pluck('assy_schedule_id')->unique()->all());

        $result = [];
        foreach ($data as $index => $row) {
            // New Group ID format: assyScheduleId-masterCircuitId
            $groupId = $row->assy_schedule_id . '-' . $row->master_circuit_id;
            $maxPrintableCutoff = isset($gatedDates[self::gateKey($row->date, $row->shift)])
                ? self::GATE_CUTOFF
                : self::MAX_CUTOFF;
            $canPrint = (int) $row->cutoff <= $maxPrintableCutoff || isset($ruleOffSchedules[$row->assy_schedule_id]);

            $result[] = [
                'DT_RowIndex' => $start + $index + 1,
                'assy_schedule_id' => $row->assy_schedule_id,
                'group_id' => $groupId,
                'master_circuit_id' => $row->master_circuit_id,
                'type' => $row->type ?? 'CUTTING',
                'shikake_code' => $row->shikake_code ?? '-',
                'cct_no' => $row->cct_no,
                'cct_code' => $row->cct_code,
                'cct_code_2' => $row->cct_code_2,
                'to_store' => $row->to_store ?? '-',
                'conveyor' => $row->conveyor,
                'machine' => $row->machine,
                'family' => $row->family,
                'qty' => $row->qty,
                'barcodes' => $row->barcodes ?? '-',
                'issue_count' => $row->issue_count,
                'sequence' => $row->sequence ?? '-',
                'date' => Carbon::parse($row->date)->format('d-m-Y'),
                'shift' => $row->shift,
                'cutoff' => $row->cutoff,
                'is_printed' => $row->is_printed,
                'last_printed_at' => $row->last_printed_at,
                'print_count' => $row->print_count ?? 0,
                'can_print' => $canPrint,
                'max_printable_cutoff' => $maxPrintableCutoff,
                'actions' => view('schedule.ekanban_circuit.actions', [
                    'row' => $row,
                    'groupId' => $groupId,
                    'canPrint' => $canPrint,
                    'maxPrintableCutoff' => $maxPrintableCutoff,
                ])->render()
            ];
        }

        return [
            'draw' => intval($request->input('draw')),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $filteredRecords,
            'data' => $result
        ];
    }

    /**
     * Get circuits for printing - using group IDs (assyScheduleId-masterCircuitId)
     */
    public function getCircuitsForPrint(array $groupIds)
    {
        // Parse group IDs (format: "assyScheduleId-masterCircuitId")
        $conditions = [];
        foreach ($groupIds as $groupId) {
            $parts = explode('-', $groupId, 2);
            if (count($parts) === 2) {
                $conditions[] = [
                    'assy_schedule_id' => $parts[0],
                    'master_circuit_id' => $parts[1]
                ];
            }
        }

        if (empty($conditions)) {
            return collect([]);
        }

        // Fetch ALL kanban records matching the group criteria
        $circuits = DB::table('assy_schedule_circuit')
            ->join('assy_schedule', 'assy_schedule_circuit.assy_schedule_id', '=', 'assy_schedule.id')
            ->join('master_conveyor', 'assy_schedule.conveyor_id', '=', 'master_conveyor.id')
            ->join('master_circuit', 'assy_schedule_circuit.master_circuit_id', '=', 'master_circuit.id')
            ->leftJoin('listing_stage', 'assy_schedule.listing_id', '=', 'listing_stage.id')
            // Jadwal dari saldo pindahan (listing sudah diarsip) membawa carline-nya sendiri.
            ->leftJoin('saldo_pindahan', 'assy_schedule.saldo_pindahan_id', '=', 'saldo_pindahan.id')
            ->where('assy_schedule.is_lock', '!=', 0)
            ->where(function($query) use ($conditions) {
                foreach ($conditions as $condition) {
                    $query->orWhere(function($q) use ($condition) {
                        $q->where('assy_schedule_circuit.assy_schedule_id', $condition['assy_schedule_id'])
                          ->where('assy_schedule_circuit.master_circuit_id', $condition['master_circuit_id']);
                    });
                }
            })
            ->select([
                'assy_schedule.*',
                'assy_schedule.id as assy_schedule_id',
                'master_conveyor.conveyor',
                DB::raw('COALESCE(listing_stage.carline, saldo_pindahan.carline) as carline'),
                'master_circuit.id as circuit_id',
                'master_circuit.type',
                'master_circuit.cct_no',
                'master_circuit.cct_code',
                'master_circuit.family',
                'master_circuit.cust_no',
                'master_circuit.kind',
                'master_circuit.size',
                'master_circuit.col',
                'master_circuit.cl',
                'master_circuit.machine',
                'master_circuit.machine_twist',
                'master_circuit.memory_twist',
                'master_circuit.sequence',
                'master_circuit.sequence_2',
                'master_circuit.terminal_1',
                'master_circuit.note_1',
                'master_circuit.gold_1',
                'master_circuit.strip_1',
                'master_circuit.acc_1',
                'master_circuit.acc_1a',
                'master_circuit.acc_1b',
                'master_circuit.acc_1c',
                'master_circuit.tube_1',
                'master_circuit.mark_1',
                'master_circuit.terminal_2',
                'master_circuit.note_2',
                'master_circuit.gold_2',
                'master_circuit.strip_2',
                'master_circuit.acc_2',
                'master_circuit.acc_2a',
                'master_circuit.acc_2b',
                'master_circuit.acc_2c',
                'master_circuit.tube_2',
                'master_circuit.mark_2',
                // Must stay named "qty" and listed after assy_schedule.* above so it
                // overrides assy_schedule.qty pulled in by the wildcard — the print
                // ticket must show the per-kanban qty, not the schedule's total qty.
                // Diambil dari qty_kanban (lot saat generate), BUKAN master_circuit.qty:
                // bila lot di master diubah sesudah generate, tiket tetap sama dengan
                // barcode-nya dan dengan saldo yang dihitung dari lot lama.
                'assy_schedule_circuit.qty_kanban as qty',
                'master_circuit.address',
                'master_circuit.ta',
                'master_circuit.tb',
                'master_circuit.t01',
                'master_circuit.t02',
                'master_circuit.t03',
                // TO 4-9 Battery Cable
                'master_circuit.t04',
                'master_circuit.t05',
                'master_circuit.t06',
                'master_circuit.t07',
                'master_circuit.t08',
                'master_circuit.t09',
                'master_circuit.qty_dc',
                // Antena Feeder
                'master_circuit.part_code',
                'master_circuit.part_no',
                'master_circuit.no_assy',
                'master_circuit.barcode_mesin',
                'master_circuit.barcode_navigasi',
                'master_circuit.barcode_process',
                'master_circuit.barcode_process_2',
                'master_circuit.barcode_shikake',
                'master_circuit.barcode_twist',
                'master_circuit.qrcode_drawing',
                'master_circuit.qrcode_ej_a',
                'master_circuit.qrcode_ej_b',
                'master_circuit.qrcode_mesin',
                // Circuit ke-2 untuk CUTTING_JAM
                'master_circuit.cct_code_2',
                'master_circuit.cct_no_2',
                'master_circuit.cust_no_2',
                'master_circuit.kind_2',
                'master_circuit.size_2',
                'master_circuit.col_2',
                'master_circuit.cl_2',
                'master_circuit.barcode_mesin_2',
                'master_circuit.shikake_code',
                'master_circuit.to_store',
                'master_circuit.released_note',
                'master_circuit.image_path',
                // Nama carline untuk judul tiket EJ/JAM. Subquery (bukan join) supaya
                // kode carline yang terdaftar di beberapa area tidak menggandakan tiket;
                // carline di area conveyor yang sama didahulukan.
                DB::raw('(SELECT mcl.name FROM master_carline mcl
                    WHERE mcl.code = master_circuit.carline AND mcl.deleted_at IS NULL
                    ORDER BY (mcl.area_id = master_conveyor.master_area_id) DESC, mcl.id
                    LIMIT 1) as carline_name'),
                // Kanban fields from assy_schedule_circuit
                'assy_schedule_circuit.issue',
                'assy_schedule_circuit.barcode_kanban',
                'assy_schedule_circuit.qrcode_shikake',
                'assy_schedule_circuit.release_date',
                'assy_schedule_circuit.qty_listing',
                'assy_schedule_circuit.qty_kanban',
                'assy_schedule_circuit.cutoff as kanban_cutoff',
                'assy_schedule_circuit.snapshot_id',
            ])
            // Match the print-machine listing's default order (shift, cutoff, sequence,
            // tanggal, conveyor) so printed tickets come out in the same order shown on
            // screen - previously ordered by cct_no/issue, which could scramble a bulk-print batch.
            ->orderBy('assy_schedule.shift')
            ->orderBy('assy_schedule_circuit.cutoff')
            ->orderBy(DB::raw('CAST(master_circuit.sequence AS UNSIGNED)'))
            ->orderBy('assy_schedule.schedule')
            ->orderBy('master_conveyor.conveyor')
            ->orderBy('assy_schedule_circuit.issue')
            ->get();

        // Isi tiket mengikuti salinan master saat generate, bukan master sekarang.
        app(KanbanSnapshotService::class)->overlayCircuits($circuits);

        return $circuits;
    }

    /**
     * Get base circuit query - Main table is assy_schedule_circuit, grouped by assy_schedule_id + master_circuit_id
     */
    private function getBaseCircuitQuery()
    {
        return DB::table('assy_schedule_circuit')
            ->join('assy_schedule', 'assy_schedule_circuit.assy_schedule_id', '=', 'assy_schedule.id')
            ->join('master_conveyor', 'assy_schedule.conveyor_id', '=', 'master_conveyor.id')
            ->join('master_circuit', 'assy_schedule_circuit.master_circuit_id', '=', 'master_circuit.id')
            ->where('assy_schedule.is_lock', '!=', 0)
            ->select([
                'assy_schedule_circuit.assy_schedule_id',
                'assy_schedule_circuit.master_circuit_id',
                'master_circuit.type',
                'master_circuit.shikake_code',
                'master_circuit.cct_no',
                'master_circuit.cct_code',
                'master_circuit.cct_code_2',
                'master_circuit.to_store',
                'master_circuit.machine',
                'master_circuit.family',
                DB::raw('MAX(assy_schedule_circuit.qty_kanban) as qty'), // lot saat generate, bukan master
                'master_conveyor.conveyor',
                'master_circuit.sequence',
                'assy_schedule.assy',
                'assy_schedule.schedule as date',
                'assy_schedule.shift',
                DB::raw('MAX(assy_schedule_circuit.cutoff) as cutoff'),
                // Aggregated fields for grouping
                DB::raw('GROUP_CONCAT(assy_schedule_circuit.barcode_kanban ORDER BY assy_schedule_circuit.issue SEPARATOR ", ") as barcodes'),
                DB::raw('GROUP_CONCAT(assy_schedule_circuit.qrcode_shikake ORDER BY assy_schedule_circuit.issue SEPARATOR ", ") as qrcodes_shikake'),
                DB::raw('COUNT(*) as issue_count'),
                // Print status - MIN means all must be printed for group to be "printed"
                DB::raw('MIN(assy_schedule_circuit.is_printed) as is_printed'),
                DB::raw('MAX(assy_schedule_circuit.last_printed_at) as last_printed_at'),
                DB::raw('MAX(assy_schedule_circuit.print_count) as print_count'),
                DB::raw('MAX(assy_schedule_circuit.snapshot_id) as snapshot_id')
            ])
            ->groupBy([
                'assy_schedule_circuit.assy_schedule_id',
                'assy_schedule_circuit.master_circuit_id',
                'master_circuit.type',
                'master_circuit.shikake_code',
                'master_circuit.cct_no',
                'master_circuit.cct_code',
                'master_circuit.cct_code_2',
                'master_circuit.to_store',
                'master_circuit.machine',
                'master_circuit.family',
                'master_circuit.qty',
                'master_conveyor.conveyor',
                'master_circuit.sequence',
                'assy_schedule.assy',
                'assy_schedule.schedule',
                'assy_schedule.shift'
            ])
;
    }

    /**
     * Check whether any of the given groups has already been printed before
     */
    public function anyAlreadyPrinted(array $groupIds): bool
    {
        foreach (GrupKanban::potong($groupIds) as $pasangan) {
            if (GrupKanban::batasi(DB::table('assy_schedule_circuit'), 'assy_schedule_circuit', 'master_circuit_id', $pasangan)->where('is_printed', true)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mark circuit group as printed - updates ALL rows in the group.
     * Returns the number of kanban rows updated.
     */
    public function markAsPrinted(array $groupIds, $userId, bool $onlyUnprinted = false): int
    {
        // Id dikumpulkan dulu, lalu satu UPDATE lewat PRIMARY KEY dengan urutan tetap. UPDATE per
        // grup memakai irisan dua index (jadwal dan master) dan mengunci ribuan baris milik grup
        // lain, sehingga beberapa PC yang selesai mencetak bersamaan saling mengunci (deadlock).
        $ids = [];
        foreach (GrupKanban::potong($groupIds) as $pasangan) {
            // SEMUA baris kanban di grup-grup ini
            array_push($ids, ...GrupKanban::batasi(DB::table('assy_schedule_circuit'), 'assy_schedule_circuit', 'master_circuit_id', $pasangan)
                // Tandai manual: baris yang sudah printed tidak disentuh (print_count tetap)
                ->when($onlyUnprinted, fn ($q) => $q->where('is_printed', 0))
                ->pluck('id'));
        }
        sort($ids);

        $updated = 0;
        foreach (array_chunk(array_unique($ids), 500) as $potong) {
            $updated += AssyScheduleCircuit::whereIn('id', $potong)
                ->when($onlyUnprinted, fn ($q) => $q->where('is_printed', 0))
                ->update([
                    'is_printed' => true,
                    'last_printed_at' => now(),
                    'last_printed_by' => $userId,
                    'print_count' => DB::raw('print_count + 1')
                ]);
        }

        return $updated;
    }

    /**
     * Baca ulang status print langsung dari database sesudah markAsPrinted(),
     * supaya operator baru melihat "Success" bila semua kanban di grup benar-benar
     * tersimpan is_printed = 1 - bukan sekadar karena perintah UPDATE terkirim.
     *
     * @return array{groups:int, groups_found:int, rows:int, unprinted_rows:int, missing_groups:array}
     */
    public function verifyPrinted(array $groupIds): array
    {
        $hasil = ['groups' => 0, 'groups_found' => 0, 'rows' => 0, 'unprinted_rows' => 0, 'missing_groups' => []];

        foreach (GrupKanban::potong($groupIds) as $pasangan) {
            $rows = GrupKanban::batasi(DB::table('assy_schedule_circuit'), 'assy_schedule_circuit', 'master_circuit_id', $pasangan)
                ->select([
                    'assy_schedule_id',
                    'master_circuit_id',
                    DB::raw('COUNT(*) as row_count'),
                    DB::raw('SUM(CASE WHEN is_printed = 1 THEN 0 ELSE 1 END) as unprinted_count'),
                ])
                ->groupBy('assy_schedule_id', 'master_circuit_id')
                ->get();

            $hasil['groups'] += count($pasangan);
            $hasil['groups_found'] += $rows->count();
            $hasil['rows'] += (int) $rows->sum('row_count');
            $hasil['unprinted_rows'] += (int) $rows->sum('unprinted_count');

            foreach ($rows as $row) {
                unset($pasangan[$row->assy_schedule_id . '-' . $row->master_circuit_id]);
            }
            array_push($hasil['missing_groups'], ...array_keys($pasangan));
        }

        return $hasil;
    }

    /**
     * Apply filters to query
     */
    private function applyFilters($query, Request $request)
    {
        $this->applyScopeFilters($query, $request);

        // Cut off filter - multi pilihan, dikirim dipisah koma ("1,3,5");
        // satu nilai ("3") tetap diterima. Kosong = semua cut off.
        if ($request->filled('cutoff')) {
            $cutoffs = array_values(array_intersect(
                array_map('intval', explode(',', (string) $request->input('cutoff'))),
                range(1, self::MAX_CUTOFF)
            ));
            if ($cutoffs) {
                $query->whereIn('assy_schedule_circuit.cutoff', $cutoffs);
            }
        }

        // Print status filter - use HAVING with MIN for group-level check
        if ($request->filled('print_status')) {
            switch ($request->print_status) {
                case 'printed':
                    // All kanbans in group must be printed
                    $query->havingRaw('MIN(assy_schedule_circuit.is_printed) = 1');
                    break;
                case 'not_printed':
                    // At least one kanban in group is not printed
                    $query->havingRaw('MIN(assy_schedule_circuit.is_printed) = 0');
                    break;
                case 'all':
                default:
                    // No filter
                    break;
            }
        }
    }

    /**
     * Highest cut off number used by the schedule.
     */
    public const MAX_CUTOFF = 5;

    /**
     * Cut off terakhir yang selalu boleh diprint. CO1 dan CO2 adalah gerbangnya:
     * selama masih ada kanban CO1/CO2 yang belum diprint, CO3 ke atas terkunci.
     * Begitu keduanya selesai, CO3, CO4, dan CO5 terbuka sekaligus.
     */
    public const GATE_CUTOFF = 2;

    /**
     * The print list needs machine and shift before it shows anything. Type may
     * stay on "all" - both cutting types share the same machines, so leaving it
     * unfiltered still produces a list that belongs to exactly one machine.
     */
    public function hasRequiredFilters(Request $request): bool
    {
        return $request->filled('machine')
            && $request->filled('shift');
    }

    /**
     * Filters that define the working scope of the print list (machine, type,
     * area, date, shift). Cut off and print status are deliberately excluded so
     * the same scope can be reused to evaluate the progressive print rule.
     */
    private function applyScopeFilters($query, Request $request)
    {
        // Machine is required
        $query->where('master_circuit.machine', $request->machine);

        // Type filter (CUTTING / CUTTING_TWIST)
        if ($request->filled('type') && $request->type !== 'all') {
            $query->where('master_circuit.type', $request->type);
        }

        // Area filter (through conveyor's master_area_id)
        if ($request->filled('area_id')) {
            $query->where('master_conveyor.master_area_id', $request->area_id);
        }

        // Range tanggal (date_start..date_end). Parameter lama "date" (satu
        // tanggal) tetap diterima. Rentang [start 00:00, end+1 00:00) supaya index
        // pada assy_schedule.schedule tetap terpakai (lihat SameDay).
        $dateStart = $this->parseDate($request->input('date_start', $request->input('date')));
        if ($dateStart) {
            $dateEnd = $this->parseDate($request->input('date_end')) ?? $dateStart->copy();
            if ($dateEnd->lt($dateStart)) {
                [$dateStart, $dateEnd] = [$dateEnd, $dateStart];
            }
            $query->where('assy_schedule.schedule', '>=', $dateStart->toDateTimeString())
                ->where('assy_schedule.schedule', '<', $dateEnd->copy()->addDay()->toDateTimeString());
        }

        // "all" = Semua Shift
        if ($request->filled('shift') && $request->shift !== 'all') {
            $query->where('assy_schedule.shift', $request->shift);
        }
    }

    /** Tanggal 'Y-m-d' dari filter jadi awal hari; null bila kosong/tidak valid. */
    private function parseDate($value): ?Carbon
    {
        $value = is_string($value) ? trim($value) : '';
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
    }

    /**
     * Progressive print rule: CO1 and CO2 are always printable. CO3 and above
     * only unlock once every CO1/CO2 kanban in the same scope
     * (machine + type + area + date + shift) has been printed - and then they
     * unlock together, not one cut off at a time.
     *
     * Filter tanggal berupa range dan shift boleh "Semua Shift", jadi aturan
     * dievaluasi per tanggal + shift: kembalikan ['Y-m-d|shift' => true] untuk
     * tanggal/shift yang masih punya CO1/CO2 belum diprint.
     */
    public function getGatedDates(Request $request): array
    {
        $query = DB::table('assy_schedule_circuit')
            ->join('assy_schedule', 'assy_schedule_circuit.assy_schedule_id', '=', 'assy_schedule.id')
            ->join('master_conveyor', 'assy_schedule.conveyor_id', '=', 'master_conveyor.id')
            ->join('master_circuit', 'assy_schedule_circuit.master_circuit_id', '=', 'master_circuit.id')
            ->where('assy_schedule.is_lock', '!=', 0)
            ->where('assy_schedule_circuit.is_printed', 0)
            ->where('assy_schedule_circuit.cutoff', '<=', self::GATE_CUTOFF)
            // Hanya CO1/CO2 di area yang memakai aturan yang menahan CO3 ke atas.
            ->whereRaw(CutoffPrintRule::SQL_RULE_ON);

        $this->applyScopeFilters($query, $request);

        // Satu saja kanban CO1/CO2 yang belum diprint sudah menahan CO3 ke atas
        // di tanggal + shift yang sama.
        return $query->selectRaw('DISTINCT DATE(assy_schedule.schedule) as d, assy_schedule.shift as s')
            ->get()
            ->mapWithKeys(fn ($r) => [self::gateKey($r->d, $r->s) => true])
            ->all();
    }

    private static function gateKey($date, $shift): string
    {
        return Carbon::parse($date)->toDateString() . '|' . $shift;
    }

    /**
     * Server-side guard for the progressive print rule - returns an error
     * message when any of the groups belongs to a cut off that is still locked
     * by an earlier, unfinished cut off. Returns null when printing is allowed.
     *
     * Scope harus per area, sama seperti getMaxPrintableCutoff(): nama mesin
     * yang sama bisa terdaftar di beberapa area (master_machine per area), dan
     * CO1/CO2 area lain tidak tampil di daftar print operator - kalau ikut
     * dihitung, CO3 yang di layar sudah terbuka malah ditolak saat diprint.
     */
    public function getCutoffOrderViolation(array $groupIds): ?string
    {
        // Pemeriksaan CO1/CO2 yang belum diprint cukup sekali per lingkup, bukan per kanban.
        $tertahan = [];

        foreach (GrupKanban::potong($groupIds) as $pasangan) {
            $grup = GrupKanban::batasi(
                DB::table('assy_schedule_circuit')
                    ->join('assy_schedule', 'assy_schedule_circuit.assy_schedule_id', '=', 'assy_schedule.id')
                    ->join('master_conveyor', 'assy_schedule.conveyor_id', '=', 'master_conveyor.id')
                    ->join('master_circuit', 'assy_schedule_circuit.master_circuit_id', '=', 'master_circuit.id'),
                'assy_schedule_circuit', 'master_circuit_id', $pasangan
            )
                ->select([
                    'assy_schedule_circuit.assy_schedule_id',
                    'assy_schedule_circuit.master_circuit_id',
                    'assy_schedule.schedule',
                    'assy_schedule.shift',
                    'master_conveyor.master_area_id',
                    'master_circuit.machine',
                    'master_circuit.type',
                    DB::raw('MAX(assy_schedule_circuit.cutoff) as cutoff'),
                ])
                ->groupBy('assy_schedule_circuit.assy_schedule_id', 'assy_schedule_circuit.master_circuit_id', 'assy_schedule.schedule', 'assy_schedule.shift',
                    'master_conveyor.master_area_id', 'master_circuit.machine', 'master_circuit.type')
                ->get()
                ->keyBy(fn ($r) => $r->assy_schedule_id . '-' . $r->master_circuit_id);

            foreach (array_keys($pasangan) as $kunci) {
                $group = $grup->get($kunci);

                // CO1 dan CO2 tidak pernah terkunci.
                if (!$group || $group->cutoff === null || (int) $group->cutoff <= self::GATE_CUTOFF) {
                    continue;
                }

                $lingkup = implode('|', [$group->schedule, $group->shift, $group->master_area_id, $group->machine, $group->type]);

                // Area yang mematikan aturan (Master Area) bebas print cut off berapa pun.
                $tertahan[$lingkup] ??= CutoffPrintRule::isOnForArea($group->master_area_id)
                    && DB::table('assy_schedule_circuit')
                        ->join('assy_schedule', 'assy_schedule_circuit.assy_schedule_id', '=', 'assy_schedule.id')
                        ->join('master_conveyor', 'assy_schedule.conveyor_id', '=', 'master_conveyor.id')
                        ->join('master_circuit', 'assy_schedule_circuit.master_circuit_id', '=', 'master_circuit.id')
                        ->where('assy_schedule.is_lock', '!=', 0)
                        ->where(fn ($q) => SameDay::where($q, 'assy_schedule.schedule', $group->schedule))
                        ->where('assy_schedule.shift', $group->shift)
                        ->where('master_conveyor.master_area_id', $group->master_area_id)
                        ->where('master_circuit.machine', $group->machine)
                        ->where('master_circuit.type', $group->type)
                        ->where('assy_schedule_circuit.is_printed', 0)
                        ->where('assy_schedule_circuit.cutoff', '<=', self::GATE_CUTOFF)
                        ->exists();

                if ($tertahan[$lingkup]) {
                    return 'Kanban Cut Off ' . $group->cutoff . ' belum bisa diprint. '
                        . 'Selesaikan print Cut Off 1 dan Cut Off 2 terlebih dahulu.';
                }
            }
        }

        return null;
    }

    /**
     * Machines available for the filter dropdown, scoped by area and type.
     * Read from master_circuit (not master_machine) so the list only offers
     * machines that actually have circuits of the selected type in that area.
     */
    public function getMachineOptions($areaId, $type = null)
    {
        if (!$areaId) {
            return collect([]);
        }

        $query = DB::table('master_circuit')
            ->join('master_conveyor', 'master_circuit.conveyor_id', '=', 'master_conveyor.id')
            // Kanban dari master yang sudah dihapus tetap harus bisa dicetak, jadi mesinnya ikut
            // ditawarkan selama kanbannya masih ada.
            ->where(fn ($q) => $q->whereNull('master_circuit.deleted_at')
                ->orWhereExists(fn ($k) => $k->selectRaw('1')->from('assy_schedule_circuit')
                    ->whereColumn('assy_schedule_circuit.master_circuit_id', 'master_circuit.id')))
            ->where('master_conveyor.master_area_id', $areaId)
            ->whereNotNull('master_circuit.machine')
            ->where('master_circuit.machine', '!=', '');

        if ($type && $type !== 'all') {
            $query->where('master_circuit.type', $type);
        }

        return $query->select('master_circuit.machine')
            ->distinct()
            ->orderBy('master_circuit.machine')
            ->pluck('machine');
    }

    /**
     * Base query for the print history - same grouping as the print list but
     * restricted to kanban that has actually been printed, plus the print
     * metadata (when, by whom, how many times).
     */
    private function getPrintHistoryQuery()
    {
        return DB::table('assy_schedule_circuit')
            ->join('assy_schedule', 'assy_schedule_circuit.assy_schedule_id', '=', 'assy_schedule.id')
            ->join('master_conveyor', 'assy_schedule.conveyor_id', '=', 'master_conveyor.id')
            ->join('master_circuit', 'assy_schedule_circuit.master_circuit_id', '=', 'master_circuit.id')
            ->leftJoin('users', 'assy_schedule_circuit.last_printed_by', '=', 'users.id')
            ->where('assy_schedule.is_lock', '!=', 0)
            ->where('assy_schedule_circuit.is_printed', 1)
            ->select([
                'assy_schedule_circuit.assy_schedule_id',
                'assy_schedule_circuit.master_circuit_id',
                'master_circuit.type',
                'master_circuit.shikake_code',
                'master_circuit.cct_no',
                'master_circuit.cct_code',
                'master_circuit.cct_code_2',
                'master_circuit.to_store',
                'master_circuit.machine',
                'master_circuit.family',
                DB::raw('MAX(assy_schedule_circuit.qty_kanban) as qty'), // lot saat generate, bukan master
                'master_conveyor.conveyor',
                'master_circuit.sequence',
                'assy_schedule.assy',
                'assy_schedule.schedule as date',
                'assy_schedule.shift',
                DB::raw('MAX(assy_schedule_circuit.cutoff) as cutoff'),
                DB::raw('GROUP_CONCAT(assy_schedule_circuit.barcode_kanban ORDER BY assy_schedule_circuit.issue SEPARATOR ", ") as barcodes'),
                DB::raw('COUNT(*) as issue_count'),
                DB::raw('MAX(assy_schedule_circuit.last_printed_at) as last_printed_at'),
                DB::raw('MAX(assy_schedule_circuit.print_count) as print_count'),
                DB::raw('MAX(users.name) as printed_by'),
                DB::raw('MAX(assy_schedule_circuit.snapshot_id) as snapshot_id'),
            ])
            ->groupBy([
                'assy_schedule_circuit.assy_schedule_id',
                'assy_schedule_circuit.master_circuit_id',
                'master_circuit.type',
                'master_circuit.shikake_code',
                'master_circuit.cct_no',
                'master_circuit.cct_code',
                'master_circuit.cct_code_2',
                'master_circuit.to_store',
                'master_circuit.machine',
                'master_circuit.family',
                'master_circuit.qty',
                'master_conveyor.conveyor',
                'master_circuit.sequence',
                'assy_schedule.assy',
                'assy_schedule.schedule',
                'assy_schedule.shift',
            ]);
    }

    /**
     * History filters - every filter is optional here (machine included). The
     * date range always reads the actual print date, which is what the history
     * screen is about.
     */
    private function applyHistoryFilters($query, Request $request)
    {
        if ($request->filled('machine') && $request->machine !== 'all') {
            $query->where('master_circuit.machine', $request->machine);
        }

        if ($request->filled('type') && $request->type !== 'all') {
            $query->where('master_circuit.type', $request->type);
        }

        if ($request->filled('area_id')) {
            $query->where('master_conveyor.master_area_id', $request->area_id);
        }

        if ($request->filled('shift')) {
            $query->where('assy_schedule.shift', $request->shift);
        }

        if ($request->filled('cutoff')) {
            $query->where('assy_schedule_circuit.cutoff', $request->cutoff);
        }

        $dateStart = $request->input('date_start');
        $dateEnd = $request->input('date_end', $dateStart);

        if ($dateStart) {
            $query->whereBetween('assy_schedule_circuit.last_printed_at', [
                Carbon::parse($dateStart)->startOfDay(),
                Carbon::parse($dateEnd)->endOfDay(),
            ]);
        }
    }

    /** Jumlah grup (baris DataTable) dari query ber-GROUP BY. */
    private function countGroups($query): int
    {
        return DB::table(DB::raw("({$query->toSql()}) as sub"))
            ->mergeBindings($query)
            ->count();
    }

    /**
     * Print history for DataTable
     */
    public function getPrintHistoryForTable(Request $request)
    {
        $query = $this->getPrintHistoryQuery();
        $this->applyHistoryFilters($query, $request);

        $totalRecords = $this->countGroups($query);

        if ($request->filled('search.value')) {
            $escapedSearch = '%' . addcslashes($request->input('search.value'), '%_') . '%';
            $query->havingRaw("(
                cct_no LIKE ?
                OR cct_code LIKE ?
                OR cct_code_2 LIKE ?
                OR to_store LIKE ?
                OR machine LIKE ?
                OR family LIKE ?
                OR barcodes LIKE ?
                OR shikake_code LIKE ?
                OR printed_by LIKE ?
            )", array_fill(0, 9, $escapedSearch));
        }

        // Tanpa pencarian hasilnya sama dengan $totalRecords - jangan hitung dua kali.
        $filteredRecords = $request->filled('search.value')
            ? $this->countGroups($query)
            : $totalRecords;

        $query->orderBy(DB::raw('MAX(assy_schedule_circuit.last_printed_at)'), 'desc')
            ->orderBy('assy_schedule.shift', 'asc')
            ->orderBy(DB::raw('MAX(assy_schedule_circuit.cutoff)'), 'asc');

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);
        $data = $length == -1 ? $query->get() : $query->skip($start)->take($length)->get();
        app(KanbanSnapshotService::class)->overlayCircuits($data);

        $result = [];
        foreach ($data as $index => $row) {
            $result[] = $this->formatHistoryRow($row, $start + $index + 1);
        }

        return [
            'draw' => intval($request->input('draw')),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $filteredRecords,
            'data' => $result,
        ];
    }

    /**
     * Full (unpaginated) history rows - used by the Excel export
     */
    public function getPrintHistoryRows(Request $request)
    {
        $query = $this->getPrintHistoryQuery();
        $this->applyHistoryFilters($query, $request);

        $rows = $query->orderBy(DB::raw('MAX(assy_schedule_circuit.last_printed_at)'), 'desc')->get();
        app(KanbanSnapshotService::class)->overlayCircuits($rows);

        return $rows->values()->map(function ($row, $index) {
            return $this->formatHistoryRow($row, $index + 1);
        });
    }

    /**
     * Shape one history row for both the DataTable and the Excel export
     */
    private function formatHistoryRow($row, int $rowIndex): array
    {
        return [
            'DT_RowIndex' => $rowIndex,
            'group_id' => $row->assy_schedule_id . '-' . $row->master_circuit_id,
            'type' => $row->type ?? 'CUTTING',
            'cct_no' => $row->cct_no,
            'cct_code' => $row->cct_code,
            'cct_code_2' => $row->cct_code_2,
            'shikake_code' => $row->shikake_code ?? '-',
            'conveyor' => $row->conveyor,
            'to_store' => $row->to_store ?? '-',
            'family' => $row->family,
            'qty' => $row->qty,
            'issue_count' => $row->issue_count,
            'sequence' => $row->sequence ?? '-',
            'barcodes' => $row->barcodes ?? '-',
            'machine' => $row->machine,
            'date' => $row->date ? Carbon::parse($row->date)->format('d-m-Y') : '-',
            'shift' => $row->shift,
            'cutoff' => $row->cutoff,
            'printed_at' => $row->last_printed_at
                ? Carbon::parse($row->last_printed_at)->format('d-m-Y H:i')
                : '-',
            'printed_by' => $row->printed_by ?? '-',
            'print_count' => $row->print_count ?? 0,
        ];
    }
}
