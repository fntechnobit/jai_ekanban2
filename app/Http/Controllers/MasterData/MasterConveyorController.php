<?php

namespace App\Http\Controllers\MasterData;

use App\Http\Controllers\Controller;
use App\Services\MasterConveyorService;
use App\Services\SirepConveyorSyncService;
use App\Http\Requests\MasterConveyorRequest;
use App\Helpers\ResponseHelper;
use App\Models\MasterArea;
use App\Models\MasterFamily;
use Illuminate\Http\Request;

class MasterConveyorController extends Controller
{
    protected $masterConveyorService;

    public function __construct(MasterConveyorService $masterConveyorService)
    {
        $this->masterConveyorService = $masterConveyorService;

        $this->middleware('check.menu:master_conveyor,can_read')->only(['index', 'datatable', 'show', 'syncPreview']);
        $this->middleware('check.menu:master_conveyor,can_create')->only(['store']);
        // Menulis kapasitas = mengubah master, jadi ikut izin update.
        $this->middleware('check.menu:master_conveyor,can_update')->only(['syncApply', 'syncAdd']);
        $this->middleware('check.menu:master_conveyor,can_update')->only(['edit', 'update']);
        $this->middleware('check.menu:master_conveyor,can_delete')->only(['destroy']);
    }

    public function index()
    {
        $areas = MasterArea::orderBy('area')->get();
        $families = MasterFamily::orderBy('family')->get();
        return view('master_data.master_conveyor.index', compact('areas', 'families'));
    }

    public function datatable(Request $request)
    {
        if ($request->ajax()) {
            $areaId = $request->get('area_id');
            $familyId = $request->get('family_id');
            $status = $request->get('status');
            return $this->masterConveyorService->getDatatable($areaId, $familyId, $status);
        }
    }

    /**
     * Pratinjau sinkronisasi kapasitas dari SIREP; tidak menulis apa pun.
     * `id` = satu conveyor (tombol sinkron di barisnya); tanpa `id` = semua conveyor.
     */
    public function syncPreview(Request $request, SirepConveyorSyncService $syncer)
    {
        $data = $request->validate(['id' => ['nullable', 'integer']]);
        $result = $syncer->sync(false, isset($data['id']) ? [(int) $data['id']] : null);

        return $result['success']
            ? ResponseHelper::success($result, $result['message'])
            : ResponseHelper::error($result['message'], 422);
    }

    /**
     * Terapkan kapasitas SIREP ke conveyor yang dicentang. Tanpa `ids` (halaman versi lama yang
     * masih terbuka) semua yang berubah diterapkan, kecuali kapasitas yang diisi manual.
     */
    public function syncApply(Request $request, SirepConveyorSyncService $syncer)
    {
        $data = $request->validate([
            'ids'   => ['sometimes', 'required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ], ['ids.required' => 'Pilih minimal satu conveyor.']);
        $result = $syncer->sync(true, isset($data['ids']) ? array_map('intval', $data['ids']) : null);

        return $result['success']
            ? ResponseHelper::success($result, $result['message'])
            : ResponseHelper::error($result['message'], 422);
    }

    /**
     * Tambahkan satu conveyor yang ada di SIREP tetapi belum di master. Sinkronisasi
     * tidak lagi menambahkannya sendiri; user memilihnya dari daftar pratinjau.
     */
    public function syncAdd(Request $request, SirepConveyorSyncService $syncer)
    {
        $data = $request->validate(['sirep_name' => ['required', 'string', 'max:255']]);
        $result = $syncer->add($data['sirep_name']);

        return $result['success']
            ? ResponseHelper::success($result['conveyor'] ?? null, $result['message'])
            : ResponseHelper::error($result['message'], 422);
    }

    public function store(MasterConveyorRequest $request)
    {
        try {
            $conveyor = $this->masterConveyorService->create($request->validated());

            return ResponseHelper::success($conveyor, "Conveyor {$conveyor->conveyor} ditambahkan.");
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage());
        }
    }

    public function show($id)
    {
        $conveyor = $this->masterConveyorService->findById($id);
        $conveyor->family_ids = $conveyor->families->pluck('id')->toArray();
        // Tanggal disiapkan di sini supaya tampilan tidak perlu mengurai format ISO.
        $conveyor->capacity_synced_label = $conveyor->capacity_synced_at
            ? $conveyor->capacity_synced_at->format('d M Y H:i')
            : null;
        $conveyor->deactivated_label = $conveyor->deactivated_at
            ? $conveyor->deactivated_at->format('d M Y H:i')
            : null;
        return ResponseHelper::success($conveyor);
    }

    public function edit($id)
    {
        $conveyor = $this->masterConveyorService->findById($id);
        $conveyor->family_ids = $conveyor->families->pluck('id')->toArray();
        // Tanggal disiapkan di sini supaya tampilan tidak perlu mengurai format ISO.
        $conveyor->capacity_synced_label = $conveyor->capacity_synced_at
            ? $conveyor->capacity_synced_at->format('d M Y H:i')
            : null;
        $conveyor->deactivated_label = $conveyor->deactivated_at
            ? $conveyor->deactivated_at->format('d M Y H:i')
            : null;
        return ResponseHelper::success($conveyor);
    }

    public function update(MasterConveyorRequest $request, $id)
    {
        try {
            $conveyor = $this->masterConveyorService->findById($id);
            $this->masterConveyorService->update($conveyor, $request->validated());
            return ResponseHelper::success($conveyor, 'Conveyor updated successfully');
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage());
        }
    }

    /** Conveyor yang sudah dipakai ditolak service; nonaktifkan dari form Edit. */
    public function destroy($id)
    {
        try {
            $conveyor = $this->masterConveyorService->findById($id);
            $this->masterConveyorService->delete($conveyor);

            return ResponseHelper::success(null, "Conveyor {$conveyor->conveyor} dihapus.");
        } catch (\DomainException $e) {
            return ResponseHelper::error($e->getMessage(), 422);
        }
    }
}
