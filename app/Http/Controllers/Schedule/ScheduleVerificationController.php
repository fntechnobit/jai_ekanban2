<?php

namespace App\Http\Controllers\Schedule;

use App\Http\Controllers\Controller;
use App\Models\AssySchedule;
use App\Models\AssyScheduleCircuit;
use App\Models\AssyScheduleShikake;
use App\Models\KanbanBalanceCircuit;
use App\Models\KanbanBalanceShikake;
use App\Models\KanbanGenerationLog;
use App\Models\MasterConveyor;
use App\Services\Schedule\AssyMasterChecker;
use App\Services\ScheduleVerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;
use Carbon\Carbon;
use App\Support\AreaPindah;

class ScheduleVerificationController extends Controller
{
    protected $scheduleVerificationService;

    public function __construct(ScheduleVerificationService $scheduleVerificationService)
    {
        $this->scheduleVerificationService = $scheduleVerificationService;
    }

    /**
     * Display the schedule verification page
     */
    public function index()
    {
        $conveyors = MasterConveyor::orderBy('conveyor', 'asc')->get();

        return view('schedule.schedule_verification.index', compact('conveyors'));
    }

    /**
     * Assy di layar verifikasi yang belum punya master circuit/shikake di conveyor ini.
     * Verifikasinya tetap boleh, tetapi assy itu tidak mendapat kanban — layar
     * menandainya dan memperingatkan sebelum dikunci.
     */
    public function assyWithoutMaster(Request $request, AssyMasterChecker $checker)
    {
        $request->validate([
            'conveyor_id' => 'required|integer',
            'assy'        => 'nullable|array|max:500',
            'assy.*'      => 'nullable|string|max:255',
        ]);

        return response()->json([
            'success' => true,
            'data'    => $checker->missing((int) $request->input('conveyor_id'), $request->input('assy', [])),
        ]);
    }

    /**
     * Get datatable data for schedule verification
     */
    public function datatable(Request $request)
    {
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $conveyorId = $request->input('conveyor_id');
        $status = $request->input('status');

        $schedules = $this->scheduleVerificationService->getDatatableQuery($startDate, $endDate, $conveyorId, $status);
        $isAdmin = Auth::user()->isAdmin();
        $pindah = array_flip(AreaPindah::conveyorIds());

        return DataTables::of($schedules)
            ->addIndexColumn()
            ->addColumn('conveyor_name', function ($schedule) {
                return $schedule->conveyor_name ?? '-';
            })
            ->addColumn('dates', function ($schedule) {
                return Carbon::parse($schedule->schedule_date)->format('d M Y');
            })
            ->addColumn('shift_name', function ($schedule) {
                return 'Shift ' . $schedule->shift;
            })
            ->addColumn('capacity', function ($schedule) {
                // Kapasitas milik SIREP. Tandai dengan jelas bila belum pernah
                // tersinkron — jadwal conveyor seperti itu dilewati saat generate.
                if (empty($schedule->capacity)) {
                    return '<span class="badge bg-danger" title="Kapasitas belum diisi di Master Conveyor. '
                        . 'Conveyor ini dilewati saat generate.">belum ada</span>';
                }

                $judul = 'Kapasitas ' . number_format($schedule->capacity) . '/shift';
                if (!empty($schedule->overtime_capacity)) {
                    $judul .= ' · lembur ' . number_format($schedule->overtime_capacity);
                }
                $judul .= $schedule->capacity_synced_at
                    ? ' · disinkron ' . $schedule->capacity_synced_at
                    : ' · diisi manual di Master Conveyor';

                return '<span class="fw-semibold text-warning-emphasis" title="' . e($judul) . '">'
                    . number_format($schedule->capacity) . '</span>';
            })
            ->addColumn('over_time', function ($schedule) {
                // Penanda lembur SIREP untuk tanggal ini.
                if ($schedule->is_overtime === null) {
                    return '<span class="badge bg-light text-dark" title="Tidak ada baris listing SIREP untuk tanggal ini">tanpa listing</span>';
                }

                return $schedule->is_overtime
                    ? '<span class="badge bg-warning text-dark" title="SIREP menyatakan hari ini overtime — CO5 dibuka">Yes</span>'
                    : '<span class="badge bg-success" title="SIREP tidak menyatakan overtime — CO5 tertutup">No</span>';
            })
            ->addColumn('api_time', function ($schedule) {
                // Kapan listing hari ini terakhir ditarik dari API SIREP.
                if (!$schedule->listing_synced_at) {
                    return '<span class="text-muted">-</span>';
                }

                $sumber = $schedule->listing_source
                    ? ' · sumber ' . strtoupper($schedule->listing_source)
                    : '';

                return '<span class="text-nowrap" title="Waktu listing ini ditarik dari API SIREP' . e($sumber) . '">'
                    . e($schedule->listing_synced_at) . '</span>';
            })
            ->addColumn('listing', function ($schedule) {
                if (!$schedule->has_assy && empty($schedule->total_listing)) return '0 (0)';
                $txt = number_format($schedule->total_listing) . ' (' . ($schedule->assy_count ?? 0) . ')';
                if (!empty($schedule->over_without_overtime)) {
                    // Demand tidak muat di kapasitas normal, tapi PPC tidak menyatakan lembur.
                    // Ini pertentangan data SIREP, bukan sekadar hari sibuk.
                    $title = 'Demand ' . number_format($schedule->listing_demand ?? 0)
                        . ' melebihi kapasitas normal ' . number_format($schedule->nominal_total ?? 0)
                        . ' (' . ($schedule->shift ?? 1) . ' shift x kapasitas), padahal SIREP tidak menyatakan lembur. '
                        . 'Kelebihan tetap dijadwalkan di CO5 shift terakhir. '
                        . 'Periksa kapasitas conveyor di SIREP atau konfirmasi overtime ke PPC.';
                    $txt .= ' <i class="fa-solid fa-triangle-exclamation text-danger" title="' . e($title) . '"></i>';
                } elseif (!empty($schedule->is_over_capacity)) {
                    $title = 'Terjadwal ' . number_format($schedule->scheduled_qty ?? 0)
                        . ' dari ' . number_format($schedule->total_listing) . ' (melebihi kapasitas)';
                    $txt .= ' <span class="badge bg-warning text-dark" title="' . e($title) . '">! over</span>';
                }
                return $txt;
            })
            ->addColumn('assy', function ($schedule) {
                return $schedule->has_assy ? ($schedule->assy_list ?: '-') : '-';
            })
            ->addColumn('status', function ($schedule) {
                if (!$schedule->has_assy) {
                    return '<span class="badge bg-secondary">No Data</span>';
                }
                if ($schedule->is_lock == 1) {
                    $badge = '<span class="badge bg-success">Verified</span>';

                    if (!empty($schedule->listing_changed_after_verify)) {
                        $title = 'Listing hari ini berubah setelah shift ini diverifikasi (perubahan terakhir '
                            . $schedule->listing_changed_at . '). Jadwal yang sudah diverifikasi tidak ikut berubah. '
                            . 'Unverify lalu verify ulang bila kanbannya belum dicetak.';
                        $badge .= ' <span class="badge bg-warning text-dark" title="' . e($title) . '">'
                            . '<i class="fa-solid fa-triangle-exclamation"></i> listing berubah</span>';
                    }

                    return $badge;
                }
                return '<span class="badge bg-danger">Pending</span>';
            })
            ->addColumn('action', function ($schedule) use ($isAdmin, $pindah) {
                if (!$schedule->has_assy) {
                    // No Data — nothing exists yet to verify, detail, or unverify.
                    return '-';
                }
                if (isset($pindah[$schedule->conveyor_id])) {
                    return '<div class="btn-group" role="group">
                        <button type="button" class="btn btn-info btn-sm text-white btn-detail"
                            data-conveyor-id="' . $schedule->conveyor_id . '"
                            data-date="' . $schedule->schedule_date . '"
                            data-shift="' . $schedule->shift . '">
                            <i class="ti ti-eye"></i> Detail
                        </button>
                        <span class="btn btn-outline-secondary btn-sm" style="cursor:help" aria-disabled="true"
                            title="Area conveyor ini sudah pindah ke e-Kanban v3. Verifikasi dan unverify dilakukan di v3.">
                            <i class="ti ti-lock"></i> Pindah ke v3
                        </span>
                    </div>';
                }
                if ($schedule->is_lock == 1) {
                    // Verified — show Detail + Unverify
                    return '<div class="btn-group" role="group">
                        <button type="button" class="btn btn-info btn-sm text-white btn-detail"
                            data-conveyor-id="' . $schedule->conveyor_id . '"
                            data-date="' . $schedule->schedule_date . '"
                            data-shift="' . $schedule->shift . '">
                            <i class="ti ti-eye"></i> Detail
                        </button>
                        <button type="button" class="btn btn-warning btn-sm btn-unverify"
                            data-conveyor-id="' . $schedule->conveyor_id . '"
                            data-date="' . $schedule->schedule_date . '"
                            data-shift="' . $schedule->shift . '">
                            <i class="ti ti-lock-open"></i> Unverify
                        </button>
                    </div>';
                }
                // Pending tetapi tanggalnya sudah lewat — tidak boleh diverifikasi lagi (lihat
                // ScheduleVerificationService::verifyBlockedReason). Isinya tetap bisa dilihat.
                // Admin tetap mendapat tombol verify, dengan peringatan sebelum form dibuka.
                if ($alasan = $this->scheduleVerificationService->verifyBlockedReason($schedule->schedule_date)) {
                    if ($isAdmin) {
                        return '<div class="btn-group" role="group">
                            <button type="button" class="btn btn-info btn-sm text-white btn-detail"
                                data-conveyor-id="' . $schedule->conveyor_id . '"
                                data-date="' . $schedule->schedule_date . '"
                                data-shift="' . $schedule->shift . '">
                                <i class="ti ti-eye"></i> Detail
                            </button>
                            <button type="button" class="btn btn-outline-danger btn-sm btn-verify"
                                data-conveyor-id="' . $schedule->conveyor_id . '"
                                data-date="' . $schedule->schedule_date . '"
                                data-shift="' . $schedule->shift . '"
                                data-past-date="1"
                                title="Khusus admin. ' . e($alasan) . '">
                                <i class="ti ti-calendar-off"></i> Verify (lampau)
                            </button>
                        </div>';
                    }

                    return '<div class="btn-group" role="group">
                        <button type="button" class="btn btn-info btn-sm text-white btn-detail"
                            data-conveyor-id="' . $schedule->conveyor_id . '"
                            data-date="' . $schedule->schedule_date . '"
                            data-shift="' . $schedule->shift . '">
                            <i class="ti ti-eye"></i> Detail
                        </button>
                        <span class="btn btn-outline-secondary btn-sm" style="cursor:help" aria-disabled="true"
                            title="' . e($alasan) . '">
                            <i class="ti ti-calendar-off"></i> Lewat
                        </span>
                    </div>';
                }

                // Pending — show Verify button (allows opening modal to drag-in from other dates)
                return '<div class="btn-group" role="group">
                    <button type="button" class="btn btn-success btn-sm text-white btn-verify"
                        data-conveyor-id="' . $schedule->conveyor_id . '" 
                        data-date="' . $schedule->schedule_date . '" 
                        data-shift="' . $schedule->shift . '">
                        <i class="ti ti-check"></i> Verify
                    </button>
                </div>';
            })
            ->rawColumns(['capacity', 'over_time', 'api_time', 'listing', 'status', 'action'])
            ->make(true);
    }

    /**
     * Get verification details for a specific schedule
     */
    public function details(Request $request)
    {
        $conveyorId = $request->input('conveyor_id');
        $date = $request->input('date');
        $shift = $request->input('shift');

        $result = $this->scheduleVerificationService->getVerificationDetails($conveyorId, $date, $shift);

        if (!$result['success']) {
            return response()->json($result, 404);
        }

        return response()->json($result);
    }

    /**
     * Periksa listing SIREP satu tanggal × conveyor sebelum form verifikasi dibuka, dan
     * susun ulang jadwal pending-nya bila listing berubah atau jadwalnya tertinggal.
     */
    public function refreshListing(Request $request)
    {
        $request->validate([
            'conveyor_id' => 'required|integer',
            'date'        => 'required|date',
        ]);

        try {
            $result = $this->scheduleVerificationService->refreshListing(
                $request->input('conveyor_id'),
                $request->input('date')
            );
        } catch (\Throwable $e) {
            Log::error('Pemeriksaan listing layar verifikasi gagal', ['error' => $e->getMessage()]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Pemeriksaan listing gagal: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json($result);
    }

    /**
     * Get available assy data for drag and drop
     */
    public function availableAssyData(Request $request)
    {
        $conveyorId = $request->input('conveyor_id');
        $date = $request->input('date');
        $shift = $request->input('shift');

        $result = $this->scheduleVerificationService->getAvailableAssyData($conveyorId, $date, $shift);

        return response()->json($result);
    }

    /**
     * Get available dates (H to H+10) that have schedules for a conveyor
     */
    public function availableDates(Request $request)
    {
        $conveyorId = $request->input('conveyor_id');
        $currentDate = $request->input('current_date');
        $currentShift = $request->input('current_shift');
        $daysRange = $request->input('days_range', 10);

        $result = $this->scheduleVerificationService->getAvailableDates(
            $conveyorId, $currentDate, $currentShift, $daysRange
        );

        return response()->json($result);
    }

    /**
     * Save verification changes
     */
    public function save(Request $request)
    {
        $request->validate([
            'conveyor_id' => 'required|integer',
            'date' => 'required|date',
            'shift' => 'required|integer',
            'schedules' => 'nullable|array',
            'schedules.*.id' => 'required|integer',
            'schedules.*.cutoff' => 'required|integer',
            'schedules.*.qty' => 'required|integer|min:1',
            'new_items' => 'nullable|array',
            'new_items.*.assy' => 'required|string',
            'new_items.*.cutoff' => 'required|integer',
            'new_items.*.qty' => 'required|integer|min:1',
        ]);

        $result = $this->scheduleVerificationService->saveVerification(
            $request->input('conveyor_id'),
            $request->input('date'),
            $request->input('shift'),
            $request->input('schedules', []),
            $request->input('new_items', [])
        );

        if (!$result['success']) {
            return response()->json($result, ($result['code'] ?? null) === ScheduleVerificationService::AREA_PINDAH ? 422 : 500);
        }

        return response()->json($result);
    }

    /**
     * Verify a schedule - lock it for specific conveyor, date and shift
     */
    public function verify(Request $request)
    {
        $data = $request->json()->all();
        
        $request->validate([
            'conveyor_id' => 'required|integer',
            'date' => 'required|date',
            'shift' => 'required|integer',
            'cutoffs' => 'nullable|array',
        ]);

        $token = $data['listing_token'] ?? $request->input('listing_token');

        // Verify tanggal lampau: hanya admin, dan hanya bila layar mengirim tanda bahwa
        // peringatannya sudah dikonfirmasi. Operator tetap ditolak oleh service.
        $allowPastDate = Auth::user()->isAdmin()
            && filter_var($data['allow_past_date'] ?? $request->input('allow_past_date', false), FILTER_VALIDATE_BOOLEAN);

        $result = $this->scheduleVerificationService->verifySchedule(
            $data['conveyor_id'] ?? $request->input('conveyor_id'),
            $data['date'] ?? $request->input('date'),
            $data['shift'] ?? $request->input('shift'),
            $data['cutoffs'] ?? $request->input('cutoffs', []),
            is_string($token) && $token !== '' ? $token : null,
            $allowPastDate
        );

        if (!$result['success']) {
            // Listing berubah: bukan kegagalan server — layar harus memuat ulang jadwal terbaru.
            // Kanban sudah tercetak: permintaan ditolak, bukan kegagalan server.
            $status = match ($result['code'] ?? null) {
                ScheduleVerificationService::LISTING_CHANGED => 409,
                ScheduleVerificationService::PRINTED_KANBAN,
                ScheduleVerificationService::AREA_PINDAH     => 422,
                default                                      => 500,
            };

            return response()->json($result, $status);
        }

        return response()->json($result);
    }

    /**
     * Preview unverify impact - show which transferred items will be restored or lost,
     * and whether the shift already has printed kanbans (only admin may continue).
     */
    public function previewUnverify(Request $request)
    {
        $request->validate([
            'conveyor_id' => 'required|integer',
            'date' => 'required|date',
            'shift' => 'required|integer',
        ]);

        $result = $this->scheduleVerificationService->previewUnverify(
            $request->input('conveyor_id'),
            $request->input('date'),
            $request->input('shift')
        );

        $result['can_force_printed'] = Auth::user()->isAdmin();

        return response()->json($result);
    }

    /**
     * Unverify a schedule - unlock it for specific conveyor, date and shift
     */
    public function unverify(Request $request)
    {
        $request->validate([
            'conveyor_id' => 'required|integer',
            'date' => 'required|date',
            'shift' => 'required|integer',
        ]);

        // Unverify shift yang kanbannya sudah tercetak: hanya admin, dan hanya bila layar
        // mengirim tanda bahwa peringatannya sudah dikonfirmasi. Operator ditolak service.
        $allowPrinted = Auth::user()->isAdmin()
            && filter_var($request->input('allow_printed', false), FILTER_VALIDATE_BOOLEAN);

        $result = $this->scheduleVerificationService->unverifySchedule(
            $request->input('conveyor_id'),
            $request->input('date'),
            $request->input('shift'),
            $allowPrinted
        );

        if (!$result['success']) {
            $status = in_array($result['code'] ?? null, [ScheduleVerificationService::PRINTED_KANBAN, ScheduleVerificationService::AREA_PINDAH], true) ? 422 : 500;

            return response()->json($result, $status);
        }

        return response()->json($result);
    }

    /**
     * Reset kanban balance (sisa & nomor_urut) to zero.
     *
     * Two modes (parameter `reset_mode`):
     *  - 'full' (default): also clears all generated kanbans and unverifies all
     *    schedules to ensure full consistency. Verified schedules must be
     *    re-verified afterwards.
     *  - 'balance_only': hanya menolkan sisa dan menghapus ledger generate.
     *    `last_nomor_urut` dipertahankan agar barcode tidak bertabrakan. Kanban
     *    and verification status are left untouched.
     *    WARNING: if generated kanbans still exist, the next generation will
     *    restart nomor_urut from 0 and may collide with existing barcodes.
     */
    public function resetBalance(Request $request)
    {
        $request->validate([
            'confirmation' => 'required|in:RESET SEMUA BALANCE',
            'conveyor_id' => 'nullable|integer|exists:master_conveyor,id',
            'reset_mode' => 'nullable|in:full,balance_only',
        ]);

        // Saldo area yang sudah pindah adalah titik awal saldonya di v3. Reset semua conveyor juga ditolak.
        $terkunci = $request->input('conveyor_id')
            ? AreaPindah::tolakConveyor($request->input('conveyor_id'))
            : (AreaPindah::daftar() ? AreaPindah::pesan(AreaPindah::daftar()) . ' Reset per conveyor untuk area lain.' : null);
        if ($terkunci) {
            return response()->json(['success' => false, 'message' => $terkunci], 422);
        }

        $balanceOnly = $request->input('reset_mode') === 'balance_only';

        try {
            DB::beginTransaction();

            $conveyorId = $request->input('conveyor_id');

            if ($conveyorId) {
                // Reset only for the selected conveyor
                $circuitCount = KanbanBalanceCircuit::where('conveyor_id', $conveyorId)->count();
                $shikakeCount = KanbanBalanceShikake::where('conveyor_id', $conveyorId)->count();

                // 1. Reset balance to zero
                // `last_nomor_urut` SENGAJA tidak dinolkan: ia adalah 4 angka terakhir
                // barcode kanban. Menurunkannya membuat barcode baru bertabrakan dengan
                // kanban yang sudah tercetak dan beredar di lapangan.
                KanbanBalanceCircuit::where('conveyor_id', $conveyorId)->update(['sisa' => 0]);
                KanbanBalanceShikake::where('conveyor_id', $conveyorId)->update(['sisa' => 0]);

                // Ledger generate harus ikut dibersihkan. Bila tidak, saldo 0 akan selamanya
                // bertentangan dengan riwayat delta-nya, dan pembalikan (unverify) berikutnya
                // akan mengurangi saldo yang sudah tidak ada — inilah sumber saldo melorot.
                $hapusLedger = KanbanGenerationLog::where('conveyor_id', $conveyorId)->delete();

                $deletedCircuitKanbans = 0;
                $deletedShikakeKanbans = 0;
                $unverifiedCount = 0;

                if (!$balanceOnly) {
                    // 2. Delete all generated kanbans for this conveyor
                    $scheduleIds = AssySchedule::where('conveyor_id', $conveyorId)->pluck('id');
                    if ($scheduleIds->isNotEmpty()) {
                        $deletedCircuitKanbans = AssyScheduleCircuit::whereIn('assy_schedule_id', $scheduleIds)->delete();
                        $deletedShikakeKanbans = AssyScheduleShikake::whereIn('assy_schedule_id', $scheduleIds)->delete();
                    }

                    // 3. Unverify all verified schedules for this conveyor
                    $unverifiedCount = AssySchedule::where('conveyor_id', $conveyorId)
                        ->where('is_lock', 1)
                        ->update([
                            'is_lock' => 0,
                            'verified_at' => null,
                            'verified_by' => null,
                            'updated_by' => auth()->id(),
                            'updated_at' => now(),
                        ]);
                }

                $conveyor = MasterConveyor::find($conveyorId);
                $conveyorName = $conveyor ? $conveyor->conveyor : $conveyorId;

                DB::commit();

                Log::warning('KANBAN BALANCE RESET: ' . ($balanceOnly ? 'Balance-only' : 'Full') . ' reset for conveyor ' . $conveyorName . ' by user ' . auth()->id(), [
                    'conveyor_id' => $conveyorId,
                    'reset_mode' => $balanceOnly ? 'balance_only' : 'full',
                    'circuit_balance_records' => $circuitCount,
                    'shikake_balance_records' => $shikakeCount,
                    'deleted_circuit_kanbans' => $deletedCircuitKanbans,
                    'deleted_shikake_kanbans' => $deletedShikakeKanbans,
                    'unverified_schedules' => $unverifiedCount,
                    'ledger_dihapus' => $hapusLedger,
                ]);

                $message = $balanceOnly
                    ? "Reset SALDO SAJA berhasil untuk conveyor {$conveyorName}. "
                        . "{$circuitCount} balance circuit dan {$shikakeCount} balance shikake di-reset ke 0. "
                        . "Kanban & status verifikasi tidak diubah. Nomor urut barcode dipertahankan."
                    : "Reset berhasil untuk conveyor {$conveyorName}. "
                        . "{$circuitCount} balance circuit dan {$shikakeCount} balance shikake di-reset ke 0. "
                        . "{$deletedCircuitKanbans} kanban circuit dan {$deletedShikakeKanbans} kanban shikake dihapus. "
                        . "{$unverifiedCount} schedule di-unverify.";

                return response()->json([
                    'success' => true,
                    'message' => $message,
                ]);
            } else {
                // Reset all
                $circuitCount = KanbanBalanceCircuit::count();
                $shikakeCount = KanbanBalanceShikake::count();

                // 1. Reset all balances to zero
                // Lihat catatan pada cabang per-conveyor: nomor urut tidak dinolkan.
                KanbanBalanceCircuit::query()->update(['sisa' => 0]);
                KanbanBalanceShikake::query()->update(['sisa' => 0]);

                $hapusLedger = KanbanGenerationLog::query()->delete();

                $deletedCircuitKanbans = 0;
                $deletedShikakeKanbans = 0;
                $unverifiedCount = 0;

                if (!$balanceOnly) {
                    // 2. Delete all generated kanbans
                    $deletedCircuitKanbans = AssyScheduleCircuit::query()->delete();
                    $deletedShikakeKanbans = AssyScheduleShikake::query()->delete();

                    // 3. Unverify all verified schedules
                    $unverifiedCount = AssySchedule::where('is_lock', 1)
                        ->update([
                            'is_lock' => 0,
                            'verified_at' => null,
                            'verified_by' => null,
                            'updated_by' => auth()->id(),
                            'updated_at' => now(),
                        ]);
                }

                DB::commit();

                Log::warning('KANBAN BALANCE RESET: ' . ($balanceOnly ? 'Balance-only' : 'Full') . ' reset ALL by user ' . auth()->id(), [
                    'reset_mode' => $balanceOnly ? 'balance_only' : 'full',
                    'circuit_balance_records' => $circuitCount,
                    'shikake_balance_records' => $shikakeCount,
                    'deleted_circuit_kanbans' => $deletedCircuitKanbans,
                    'deleted_shikake_kanbans' => $deletedShikakeKanbans,
                    'unverified_schedules' => $unverifiedCount,
                    'ledger_dihapus' => $hapusLedger,
                ]);

                $message = $balanceOnly
                    ? "Reset SALDO SAJA berhasil. "
                        . "{$circuitCount} balance circuit dan {$shikakeCount} balance shikake di-reset ke 0. "
                        . "Kanban & status verifikasi tidak diubah. Nomor urut barcode dipertahankan."
                    : "Reset berhasil. "
                        . "{$circuitCount} balance circuit dan {$shikakeCount} balance shikake di-reset ke 0. "
                        . "{$deletedCircuitKanbans} kanban circuit dan {$deletedShikakeKanbans} kanban shikake dihapus. "
                        . "{$unverifiedCount} schedule di-unverify.";

                return response()->json([
                    'success' => true,
                    'message' => $message,
                ]);
            }
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('KANBAN BALANCE RESET FAILED: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Reset gagal: ' . $e->getMessage(),
            ], 500);
        }
    }
}
