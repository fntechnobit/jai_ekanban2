<?php

namespace App\Services;

use App\Enums\CircuitType;
use App\Imports\CuttingStoImport;
use App\Imports\ShikakeStoImport;
use App\Models\MasterConveyor;
use App\Models\AdditionLogCircuit;
use App\Models\AdditionLogShikake;
use App\Models\KanbanBalanceCircuit;
use App\Models\KanbanBalanceShikake;
use App\Models\MasterCircuit;
use App\Models\MasterShikake;
use App\Support\StoBerulang;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;

class AdditionService
{
    /** Minus = barang kurang sebanyak itu, dan kanban berikutnya otomatis menutupnya. */
    public static function balanceBadge(int $balance): string
    {
        if ($balance < 0) {
            return '<span class="badge bg-danger" title="Kurang ' . number_format(-$balance) . ' pcs. Kanban berikutnya otomatis menutupnya.">'
                . number_format($balance) . '</span>';
        }

        return '<span class="badge ' . ($balance > 0 ? 'bg-success' : 'bg-secondary') . '">' . number_format($balance) . '</span>';
    }

    /**
     * Badge type circuit untuk tabel addition & defect cutting.
     */
    public static function circuitTypeBadge(?string $type): string
    {
        $circuitType = CircuitType::fromRaw($type);
        $class = match ($circuitType) {
            CircuitType::CUTTING_TWIST => 'bg-info',
            CircuitType::CUTTING_EJ => 'bg-success',
            CircuitType::CUTTING_JAM => 'bg-dark',
            CircuitType::CUTTING_MINICOAX => 'bg-secondary',
            CircuitType::CUTTING_ANTENA_FEEDER => 'bg-light text-dark border border-dark',
            CircuitType::CUTTING_BATTERY_CABLE => 'bg-danger',
            default => 'bg-primary',
        };

        return '<span class="badge ' . $class . '">' . $circuitType->shortLabel() . '</span>';
    }

    /**
     * Get datatable for cutting/circuit with balance info (Addition context).
     */
    public function getCuttingDatatable($conveyorId = null, $type = null, $areaId = null)
    {
        $query = MasterCircuit::query()
            ->join('master_conveyor', 'master_circuit.conveyor_id', '=', 'master_conveyor.id')
            ->leftJoin('kanban_balance_circuit', function ($join) {
                $join->on('kanban_balance_circuit.master_circuit_id', '=', 'master_circuit.id')
                     ->on('kanban_balance_circuit.conveyor_id', '=', 'master_circuit.conveyor_id');
            })
            ->whereNull('master_circuit.deleted_at')
            ->whereNull('master_conveyor.deleted_at')
            ->select([
                'master_circuit.id',
                'master_circuit.conveyor_id',
                'master_circuit.type',
                'master_circuit.carline',
                'master_conveyor.conveyor as conveyor_name',
                'master_circuit.cct_no',
                'master_circuit.cct_code',
                'master_circuit.cct_no_2',
                'master_circuit.cct_code_2',
                'master_circuit.shikake_code',
                'master_circuit.family',
                'master_circuit.qty',
                'master_circuit.machine',
                'master_circuit.sequence',
                DB::raw('COALESCE(kanban_balance_circuit.sisa, 0) as balance'),
            ]);

        if ($conveyorId) {
            $query->where('master_circuit.conveyor_id', $conveyorId);
        }
        if ($type) {
            $query->where('master_circuit.type', $type);
        }
        if ($areaId) {
            $query->where('master_conveyor.master_area_id', $areaId);
        }

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('type_badge', function ($row) {
                return self::circuitTypeBadge($row->type);
            })
            // JAM = 1 kanban untuk 2 circuit: tampilkan kedua CCT
            ->editColumn('cct_no', fn ($row) => $row->cct_no_2 ? $row->cct_no . ' / ' . $row->cct_no_2 : $row->cct_no)
            ->editColumn('cct_code', fn ($row) => $row->cct_code_2 ? $row->cct_code . ' / ' . $row->cct_code_2 : $row->cct_code)
            ->addColumn('balance_display', fn ($row) => self::balanceBadge((int) $row->balance))
            ->addColumn('action', function ($row) {
                $balance  = (int) $row->balance;
                // Jumlah shift tidak lagi tersimpan per conveyor; entri manual
                // memakai pilihan tetap sebanyak batas shift yang berlaku.
                $shiftQty = \App\Services\Schedule\ShiftCapacityCalculator::MAX_SHIFT;
                return '<button type="button" class="btn btn-success btn-sm btn-addition" '
                     . 'data-id="' . $row->id . '" '
                     . 'data-conveyor-id="' . $row->conveyor_id . '" '
                     . 'data-conveyor="' . e($row->conveyor_name) . '" '
                     . 'data-cct-no="' . e($row->cct_no) . '" '
                     . 'data-cct-code="' . e($row->cct_code) . '" '
                     . 'data-balance="' . $balance . '" '
                     . 'data-shift-qty="' . $shiftQty . '">'
                     . '<i class="fa-solid fa-circle-plus me-1"></i> Add'
                     . '</button>';
            })
            ->rawColumns(['type_badge', 'balance_display', 'action'])
            ->make(true);
    }

    /**
     * Get datatable for shikake with balance info (Addition context).
     */
    public function getShikakeDatatable($conveyorId = null, $processType = null, $areaId = null)
    {
        $query = MasterShikake::query()
            ->join('master_conveyor', 'master_shikake.conveyor_id', '=', 'master_conveyor.id')
            ->leftJoin('kanban_balance_shikake', function ($join) {
                $join->on('kanban_balance_shikake.master_shikake_id', '=', 'master_shikake.id')
                     ->on('kanban_balance_shikake.conveyor_id', '=', 'master_shikake.conveyor_id');
            });
        MasterShikake::joinIdentifierTables($query);
        $query->whereNull('master_shikake.deleted_at')
            ->whereNull('master_conveyor.deleted_at')
            ->select(array_merge([
                'master_shikake.id',
                'master_shikake.conveyor_id',
                'master_shikake.process',
                'master_shikake.carline',
                'master_conveyor.conveyor as conveyor_name',
                'master_shikake.machine',
                'master_shikake.qty',
                'master_shikake.family',
                'master_shikake.sequence',
                DB::raw('COALESCE(kanban_balance_shikake.sisa, 0) as balance'),
            ], MasterShikake::identifierSelectColumns()));

        if ($conveyorId) {
            $query->where('master_shikake.conveyor_id', $conveyorId);
        }
        if ($processType) {
            $query->where('master_shikake.process', $processType);
        }
        if ($areaId) {
            $query->where('master_conveyor.master_area_id', $areaId);
        }

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('process_badge', function ($row) {
                $colors = [
                    'BONDER'    => 'bg-primary',
                    'DBL CRIMP' => 'bg-warning text-dark',
                    'JOINT'     => 'bg-success',
                    'SHIELD'    => 'bg-info',
                    'TWIST'     => 'bg-secondary',
                ];
                $color = $colors[strtoupper($row->process)] ?? 'bg-dark';
                return '<span class="badge ' . $color . '">' . e($row->process) . '</span>';
            })
            ->addColumn('kode_shikake', function ($row) {
                return MasterShikake::resolveIdentifier($row);
            })
            ->addColumn('balance_display', fn ($row) => self::balanceBadge((int) $row->balance))
            ->addColumn('action', function ($row) {
                $balance  = (int) $row->balance;
                // Jumlah shift tidak lagi tersimpan per conveyor; entri manual
                // memakai pilihan tetap sebanyak batas shift yang berlaku.
                $shiftQty = \App\Services\Schedule\ShiftCapacityCalculator::MAX_SHIFT;
                return '<button type="button" class="btn btn-success btn-sm btn-addition" '
                     . 'data-id="' . $row->id . '" '
                     . 'data-conveyor-id="' . $row->conveyor_id . '" '
                     . 'data-conveyor="' . e($row->conveyor_name) . '" '
                     . 'data-process="' . e($row->process) . '" '
                     . 'data-machine="' . e($row->machine) . '" '
                     . 'data-balance="' . $balance . '" '
                     . 'data-shift-qty="' . $shiftQty . '">'
                     . '<i class="fa-solid fa-circle-plus me-1"></i> Add'
                     . '</button>';
            })
            ->rawColumns(['process_badge', 'balance_display', 'action'])
            ->make(true);
    }

    /**
     * Get datatable for addition history (combined circuit + shikake).
     */
    public function getHistoryDatatable($type = 'circuit', $filters = [])
    {
        if ($type === 'shikake') {
            $query = AdditionLogShikake::with(['conveyor', 'masterShikake', 'creator'])
                ->select('addition_log_shikake.*')
                ->selectSub($this->currentBalanceQuery('shikake'), 'current_balance');

            if (!empty($filters['shikake_type'])) {
                $query->where('shikake_type', $filters['shikake_type']);
            }
        } else {
            $query = AdditionLogCircuit::with(['conveyor', 'masterCircuit', 'creator'])
                ->select('addition_log_circuit.*')
                ->selectSub($this->currentBalanceQuery('circuit'), 'current_balance');
        }

        if (!empty($filters['date_from'])) {
            $query->where('addition_date', '>=', $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $query->where('addition_date', '<=', $filters['date_to']);
        }
        if (!empty($filters['conveyor_id'])) {
            $query->where('conveyor_id', $filters['conveyor_id']);
        }
        if (!empty($filters['shift'])) {
            $query->where('shift', $filters['shift']);
        }

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('date_display', function ($row) {
                return $row->addition_date ? $row->addition_date->format('Y-m-d') : '-';
            })
            ->addColumn('shift_display', function ($row) {
                if ($row->shift == 0) {
                    return '<span class="badge bg-secondary">Admin</span>';
                }
                return '<span class="badge bg-info">S' . $row->shift . '</span>';
            })
            ->addColumn('conveyor_display', function ($row) {
                return $row->conveyor?->conveyor ?? '-';
            })
            ->addColumn('code_display', function ($row) use ($type) {
                if ($type === 'shikake') {
                    return $row->masterShikake?->machine ?? "SHK-{$row->master_shikake_id}";
                }
                if ($row->masterCircuit) {
                    return $row->masterCircuit->cct_no . ' - ' . $row->masterCircuit->cct_code;
                }
                return "Circuit #{$row->master_circuit_id}";
            })
            ->addColumn('type_display', function ($row) {
                if (isset($row->shikake_type) && $row->shikake_type) {
                    $colors = [
                        'BONDER'    => 'bg-primary',
                        'DBL_CRIMP' => 'bg-warning text-dark',
                        'JOINT'     => 'bg-success',
                        'SHIELD'    => 'bg-info',
                        'TWIST'     => 'bg-secondary',
                    ];
                    $color = $colors[$row->shikake_type] ?? 'bg-dark';
                    return '<span class="badge ' . $color . '">' . $row->shikake_type . '</span>';
                }
                return '-';
            })
            ->addColumn('qty_display', function ($row) {
                return '<span class="text-success fw-bold">+' . number_format($row->qty_addition) . '</span>';
            })
            ->addColumn('reason_display', function ($row) {
                if ($row->reason) {
                    $short = \Illuminate\Support\Str::limit($row->reason, 30);
                    return '<span data-bs-toggle="tooltip" title="' . e($row->reason) . '">' . e($short) . '</span>';
                }
                return '<span class="text-muted">-</span>';
            })
            ->addColumn('creator_name', function ($row) {
                return $row->creator?->name ?? '-';
            })
            ->orderColumn('date_display', function ($query, $order) {
                $query->orderBy('addition_date', $order);
            })
            ->rawColumns(['shift_display', 'type_display', 'qty_display', 'reason_display'])
            ->make(true);
    }

    /**
     * Saldo terkini item pada baris history — angka yang sama dengan halaman Add.
     * balance_after hanya potret saat add; saldo terus berubah oleh verifikasi listing.
     */
    private function currentBalanceQuery(string $type): \Illuminate\Database\Query\Builder
    {
        return DB::table("kanban_balance_{$type} as b")
            ->selectRaw('COALESCE(MAX(b.sisa), 0)')
            ->whereColumn('b.conveyor_id', "addition_log_{$type}.conveyor_id")
            ->whereColumn("b.master_{$type}_id", "addition_log_{$type}.master_{$type}_id");
    }

    /**
     * Record an addition and increase balance.
     *
     * @param string $type        'circuit' or 'shikake'
     * @param int    $conveyorId
     * @param array  $params      master_circuit_id OR master_shikake_id + shikake_type
     * @param int    $qtyAddition Amount to add to balance
     * @param array  $meta        date, shift, reason
     */
    public function recordAddition(
        string $type,
        int $conveyorId,
        array $params,
        int $qtyAddition,
        array $meta
    ): array {
        DB::beginTransaction();

        try {
            Log::info('AdditionService: Recording addition', [
                'type'         => $type,
                'conveyor_id'  => $conveyorId,
                'params'       => $params,
                'qty_addition' => $qtyAddition,
                'meta'         => $meta,
            ]);

            if ($qtyAddition <= 0) {
                throw new \Exception('Addition quantity must be greater than zero.');
            }

            // Conveyor dikunci lebih dulu, urutan yang sama dengan verifikasi dan generate: kalau salah
            // satunya sedang berjalan, addition menunggu sampai selesai. Tanpa ini keduanya saling
            // menunggu (deadlock) saat baris log menyentuh conveyor lewat foreign key.
            MasterConveyor::withoutGlobalScope('restrictedByArea')->whereKey($conveyorId)->lockForUpdate()->first(['id']);

            // 1. Get or create balance record
            if ($type === 'circuit') {
                $balance = KanbanBalanceCircuit::kunci($conveyorId, (int) $params['master_circuit_id']);
            } else {
                $balance = KanbanBalanceShikake::kunci($conveyorId, (int) $params['master_shikake_id']);
            }

            // Item baru di master yang belum pernah di-generate/verifikasi belum
            // punya baris saldo. Buat saldo awal 0 seperti yang dilakukan
            // KanbanGeneratorService, asalkan master memang milik conveyor ini.
            if (!$balance) {
                if ($type === 'circuit') {
                    if (!MasterCircuit::where('id', $params['master_circuit_id'])->where('conveyor_id', $conveyorId)->exists()) {
                        throw new \Exception('Circuit is not registered on this conveyor.');
                    }
                    $balance = KanbanBalanceCircuit::findOrCreate($conveyorId, $params['master_circuit_id']);
                } else {
                    if (!MasterShikake::where('id', $params['master_shikake_id'])->where('conveyor_id', $conveyorId)->exists()) {
                        throw new \Exception('Shikake is not registered on this conveyor.');
                    }
                    $balance = KanbanBalanceShikake::findOrCreate($conveyorId, $params['master_shikake_id']);
                }
            }

            $balanceBefore = $balance->sisa;
            $balanceAfter  = $balanceBefore + $qtyAddition;

            // 2. Increase balance
            $balance->update(['sisa' => $balanceAfter]);

            // 3. Log the addition
            if ($type === 'circuit') {
                AdditionLogCircuit::create([
                    'conveyor_id'       => $conveyorId,
                    'master_circuit_id' => $params['master_circuit_id'],
                    'addition_date'     => $meta['date'],
                    'shift'             => $meta['shift'],
                    'qty_addition'      => $qtyAddition,
                    'balance_before'    => $balanceBefore,
                    'balance_after'     => $balanceAfter,
                    'reason'            => $meta['reason'] ?? null,
                    'created_by'        => Auth::id(),
                ]);
            } else {
                AdditionLogShikake::create([
                    'conveyor_id'       => $conveyorId,
                    'master_shikake_id' => $params['master_shikake_id'],
                    'shikake_type'      => $params['shikake_type'] ?? null,
                    'addition_date'     => $meta['date'],
                    'shift'             => $meta['shift'],
                    'qty_addition'      => $qtyAddition,
                    'balance_before'    => $balanceBefore,
                    'balance_after'     => $balanceAfter,
                    'reason'            => $meta['reason'] ?? null,
                    'created_by'        => Auth::id(),
                ]);
            }

            DB::commit();

            Log::info('AdditionService: Addition recorded successfully', [
                'balance_before' => $balanceBefore,
                'balance_after'  => $balanceAfter,
            ]);

            return [
                'success'        => true,
                'message'        => "Balance increased from {$balanceBefore} to {$balanceAfter}",
                'balance_before' => $balanceBefore,
                'balance_after'  => $balanceAfter,
            ];

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('AdditionService: Failed to record addition', ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Parse an STO circuit scan history file (jai_sto_wip export) and match
     * its CCT Codes against the selected conveyor's circuits, WITHOUT writing
     * anything to the database. Used to render a preview before commit.
     */
    public function previewCuttingSto(string $filePath, int $conveyorId): array
    {
        return $this->buildStoPreview(new CuttingStoImport($conveyorId), $filePath, KanbanBalanceCircuit::class, 'master_circuit_id', $conveyorId, 'circuit');
    }

    /**
     * Same as previewCuttingSto(), for the drawing (shikake) kanban scans of
     * the same STO export.
     */
    public function previewShikakeSto(string $filePath, int $conveyorId): array
    {
        return $this->buildStoPreview(new ShikakeStoImport($conveyorId), $filePath, KanbanBalanceShikake::class, 'master_shikake_id', $conveyorId, 'shikake');
    }

    /**
     * Run an STO importer and attach each matched row's current balance;
     * `is_new` marks items with no balance record yet, which the commit
     * initializes from 0.
     */
    private function buildStoPreview(CuttingStoImport $importer, string $filePath, string $balanceModel, string $key, int $conveyorId, string $jenis): array
    {
        $matched = $importer->parse($filePath);
        $notFoundCodes = $importer->getNotFoundCodes();

        $balances = $balanceModel::where('conveyor_id', $conveyorId)
            ->whereIn($key, array_column($matched, $key))
            ->pluck('sisa', $key);

        foreach ($matched as &$row) {
            $row['is_new']  = !$balances->has($row[$key]);
            $row['balance'] = (int) $balances->get($row[$key], 0);
        }
        unset($row);

        [$matched, $berulang] = StoBerulang::tandai('addition', $jenis, $conveyorId, $matched);

        return [
            'total_rows'      => $importer->getTotalRows(),
            'matched'         => $matched,
            'matched_count'   => count($matched),
            'new_count'       => count(array_filter(array_column($matched, 'is_new'))),
            'total_qty'       => array_sum(array_column($matched, 'qty')),
            'not_found_codes' => $notFoundCodes,
            'not_found_count' => count($notFoundCodes),
            'berulang'        => $berulang,
        ];
    }

    /**
     * Apply a batch of previously previewed rows as balance additions for the
     * selected conveyor, date and shift. Intended to be called once per chunk
     * so the caller can render incremental progress.
     *
     * @param array $items Each: ['master_circuit_id' => int, 'cct_code' => string, 'qty' => int]
     */
    public function commitCuttingAdditions(int $conveyorId, string $date, int $shift, array $items): array
    {
        $successCount = 0;
        $errors = [];

        foreach ($items as $item) {
            $result = $this->recordAddition(
                'circuit',
                $conveyorId,
                ['master_circuit_id' => $item['master_circuit_id']],
                $item['qty'],
                [
                    'date'   => $date,
                    'shift'  => $shift,
                    'reason' => 'Import STO Circuit Scan History (CCT ' . $item['cct_code'] . ')',
                ]
            );

            if ($result['success']) {
                $successCount++;
            } else {
                $errors[] = "{$item['cct_code']}: {$result['message']}";
            }
        }

        return [
            'success'       => true,
            'success_count' => $successCount,
            'failed_count'  => count($items) - $successCount,
            'errors'        => $errors,
        ];
    }

    /**
     * Shikake counterpart of commitCuttingAdditions().
     *
     * @param array $items Each: ['master_shikake_id' => int, 'code' => string, 'qty' => int]
     */
    public function commitShikakeAdditions(int $conveyorId, string $date, int $shift, array $items): array
    {
        $successCount = 0;
        $errors = [];

        $processes = MasterShikake::whereIn('id', array_column($items, 'master_shikake_id'))->pluck('process', 'id');

        foreach ($items as $item) {
            $result = $this->recordAddition(
                'shikake',
                $conveyorId,
                [
                    'master_shikake_id' => $item['master_shikake_id'],
                    'shikake_type'      => $processes->get($item['master_shikake_id']),
                ],
                $item['qty'],
                [
                    'date'   => $date,
                    'shift'  => $shift,
                    'reason' => 'Import STO Circuit Scan History (Drawing ' . $item['code'] . ')',
                ]
            );

            if ($result['success']) {
                $successCount++;
            } else {
                $errors[] = "{$item['code']}: {$result['message']}";
            }
        }

        return [
            'success'       => true,
            'success_count' => $successCount,
            'failed_count'  => count($items) - $successCount,
            'errors'        => $errors,
        ];
    }

    /**
     * Get current balance for a circuit.
     */
    public function getCircuitBalance(int $conveyorId, int $masterCircuitId): ?array
    {
        $balance = KanbanBalanceCircuit::where([
            'conveyor_id'       => $conveyorId,
            'master_circuit_id' => $masterCircuitId,
        ])->first();

        if (!$balance) {
            return null;
        }

        return [
            'sisa'               => $balance->sisa,
            'last_nomor_urut'    => $balance->last_nomor_urut,
            'last_schedule_date' => $balance->last_schedule_date?->format('Y-m-d'),
            'last_shift'         => $balance->last_shift,
        ];
    }

    /**
     * Get current balance for a shikake.
     */
    public function getShikakeBalance(int $conveyorId, int $masterShikakeId): ?array
    {
        $balance = KanbanBalanceShikake::where([
            'conveyor_id'       => $conveyorId,
            'master_shikake_id' => $masterShikakeId,
        ])->first();

        if (!$balance) {
            return null;
        }

        return [
            'sisa'               => $balance->sisa,
            'last_nomor_urut'    => $balance->last_nomor_urut,
            'last_schedule_date' => $balance->last_schedule_date?->format('Y-m-d'),
            'last_shift'         => $balance->last_shift,
        ];
    }

    /**
     * Get circuits with their balance for a conveyor (all circuits, not only with sisa > 0).
     */
    public function getCircuitsWithBalance(int $conveyorId)
    {
        return KanbanBalanceCircuit::where('conveyor_id', $conveyorId)
            ->with('masterCircuit')
            ->orderBy('master_circuit_id')
            ->get();
    }

    /**
     * Get shikakes with their balance for a conveyor and optional type filter.
     */
    public function getShikakesWithBalance(int $conveyorId, ?string $shikakeType = null)
    {
        $query = KanbanBalanceShikake::where('conveyor_id', $conveyorId)
            ->with('masterShikake');

        return $query->get()->filter(function ($balance) use ($shikakeType) {
            if (!$shikakeType) {
                return true;
            }
            return $balance->masterShikake
                && strtoupper($balance->masterShikake->process) === strtoupper($shikakeType);
        });
    }

    /**
     * Get circuit addition summary for a period.
     */
    public function getCircuitAdditionSummary(string $dateFrom, string $dateTo, ?int $conveyorId = null): array
    {
        $query = AdditionLogCircuit::whereBetween('addition_date', [$dateFrom, $dateTo]);

        if ($conveyorId) {
            $query->where('conveyor_id', $conveyorId);
        }

        return [
            'total_qty'   => (clone $query)->sum('qty_addition'),
            'total_count' => (clone $query)->count(),
        ];
    }

    /**
     * Get shikake addition summary for a period.
     */
    public function getShikakeAdditionSummary(string $dateFrom, string $dateTo, ?int $conveyorId = null): array
    {
        $query = AdditionLogShikake::whereBetween('addition_date', [$dateFrom, $dateTo]);

        if ($conveyorId) {
            $query->where('conveyor_id', $conveyorId);
        }

        $total = (clone $query)->sum('qty_addition');
        $count = (clone $query)->count();

        $byType = AdditionLogShikake::whereBetween('addition_date', [$dateFrom, $dateTo])
            ->when($conveyorId, fn ($q) => $q->where('conveyor_id', $conveyorId))
            ->selectRaw('shikake_type, SUM(qty_addition) as total_qty, COUNT(*) as count')
            ->groupBy('shikake_type')
            ->get()
            ->keyBy('shikake_type')
            ->toArray();

        return [
            'total_qty'   => $total,
            'total_count' => $count,
            'by_type'     => $byType,
        ];
    }
}
