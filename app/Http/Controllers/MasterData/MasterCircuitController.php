<?php

namespace App\Http\Controllers\MasterData;

use App\Enums\CircuitType;
use App\Http\Controllers\Controller;
use App\Services\MasterCircuitService;
use App\Helpers\ResponseHelper;
use App\Helpers\ImageHelper;
use App\Models\MasterArea;
use App\Models\MasterConveyor;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MasterCircuitController extends Controller
{
    protected $masterCircuitService;

    public function __construct(MasterCircuitService $masterCircuitService)
    {
        $this->masterCircuitService = $masterCircuitService;

        $this->middleware('check.menu:master_circuit,can_read')->only(['index', 'datatable', 'show', 'filterOptions']);
        $this->middleware('check.menu:master_circuit,can_create')->only(['create', 'store', 'importForm', 'import']);
        $this->middleware('check.menu:master_circuit,can_update')->only(['edit', 'update', 'uploadDrawing']);
        $this->middleware('check.menu:master_circuit,can_delete')->only(['destroy', 'removeByConveyor']);
    }

    public function index()
    {
        $areas = MasterArea::orderBy('area')->get();
        $conveyors = MasterConveyor::orderBy('conveyor')->get();
        return view('master_data.master_circuit.index', compact('areas', 'conveyors'));
    }

    public function datatable(Request $request)
    {
        if ($request->ajax()) {
            return $this->masterCircuitService->getDatatable(
                $request->only(['area_id', 'family', 'conveyor_id', 'type', 'machine'])
            );
        }
    }

    /**
     * Family / Conveyor / Machine options for the cascading filter and remove form.
     */
    public function filterOptions(Request $request)
    {
        return ResponseHelper::success($this->masterCircuitService->getFilterOptions(
            $request->only(['area_id', 'family', 'conveyor_id', 'type'])
        ));
    }

    public function create()
    {
        $areas = MasterArea::orderBy('area')->get();
        $conveyors = MasterConveyor::orderBy('conveyor')->get();
        return view('master_data.master_circuit.form', compact('areas', 'conveyors'));
    }

    public function store(Request $request)
    {
        try {
            $circuit = $this->masterCircuitService->create($request->all());
            return ResponseHelper::success($circuit, 'Circuit created successfully');
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage());
        }
    }

    public function show($id)
    {
        if (request()->ajax()) {
            $circuit = $this->masterCircuitService->findById($id);
            $circuit->load('assemblies', 'conveyor');
            
            // Convert to array to prevent auto-serialization
            $data = $circuit->toArray();
            
            return ResponseHelper::success($data);
        }
        
        $circuit = $this->masterCircuitService->findById($id);
        return view('master_data.master_circuit.view', compact('circuit'));
    }

    public function edit($id)
    {
        $circuit = $this->masterCircuitService->findById($id);
        $circuit->load('assemblies');
        $areas = MasterArea::orderBy('area')->get();
        $conveyors = MasterConveyor::orderBy('conveyor')->get();
        return view('master_data.master_circuit.form', compact('circuit', 'areas', 'conveyors'));
    }

    public function update(Request $request, $id)
    {
        try {
            $circuit = $this->masterCircuitService->findById($id);
            
            if ($request->has('qty') && (!ctype_digit(trim((string) $request->input('qty'))) || (int) $request->input('qty') < 1)) {
                return ResponseHelper::error('Qty (isi per kanban) harus angka bulat lebih dari 0.');
            }

            $data = $request->all();
            
            // Handle image upload
            if ($request->hasFile('image')) {
                $image = $request->file('image');
                $imageName = ImageHelper::resizeAndSave($image, 'uploads/circuit', 450);
                $data['image_path'] = 'uploads/circuit/' . $imageName;
                
                // Gambar lama TIDAK dihapus: kanban yang sudah terbit mencetak salinan master
                // (kanban_snapshot_circuit) yang masih menunjuk ke berkas itu.
            }
            
            $this->masterCircuitService->update($circuit, $data);
            return ResponseHelper::success($circuit, 'Circuit updated successfully');
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage());
        }
    }

    public function destroy($id)
    {
        try {
            $circuit = $this->masterCircuitService->findById($id);
            $this->masterCircuitService->delete($circuit);
            return ResponseHelper::success(null, 'Circuit deleted successfully');
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 422);
        }
    }

    public function importForm()
    {
        $areas = MasterArea::orderBy('area')->get();
        $conveyors = MasterConveyor::orderBy('conveyor')->get();
        return view('master_data.master_circuit.import', compact('areas', 'conveyors'));
    }

    public function import(Request $request)
    {
        try {
            $request->validate([
                'area_id' => 'required|exists:master_area,id',
                'conveyor_id' => 'required|exists:master_conveyor,id',
                'file' => 'required|file|mimes:xlsx,xls|max:10240',
                'rows_start' => 'required|integer|min:1',
            ]);

            // Imported rows take their area from the conveyor, so it must be in the chosen area.
            $conveyor = MasterConveyor::findOrFail($request->input('conveyor_id'));
            if ((int) $conveyor->master_area_id !== (int) $request->input('area_id')) {
                throw ValidationException::withMessages([
                    'conveyor_id' => "Conveyor {$conveyor->conveyor} is not in the selected area. Set the conveyor's area in Master Conveyor first.",
                ]);
            }

            $file = $request->file('file');
            $conveyorId = $request->input('conveyor_id');
            $rowsStart = $request->input('rows_start', 2);

            // Import the data
            $result = $this->masterCircuitService->import($file->getRealPath(), $conveyorId, $rowsStart);

            if ($result['success']) {
                $message = "Import completed successfully. {$result['success_count']} records imported";
                if ($result['failed_count'] > 0) {
                    $message .= ", {$result['failed_count']} records failed.";
                }
                
                return ResponseHelper::success([
                    'result' => $result,
                    'errors' => $result['errors'] ?? []
                ], $message);
            } else {
                return ResponseHelper::error('Import failed', 422);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            $errors = [];
            foreach ($e->errors() as $field => $messages) {
                $errors[$field] = $messages[0];
            }
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $errors
            ], 422);
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 422);
        }
    }

    public function downloadTemplate()
    {
        $filePath = public_path('docs/Template_Cutting.xlsx');
        
        if (!file_exists($filePath)) {
            return ResponseHelper::error('Template file not found', 404);
        }
        
        return response()->download($filePath, 'Template_Cutting.xlsx');
    }

    public function uploadDrawing(Request $request, $id)
    {
        try {
            $request->validate([
                'drawing' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120',
            ]);

            $circuit = $this->masterCircuitService->findById($id);

            $drawing = $request->file('drawing');
            $imageName = ImageHelper::resizeAndSave($drawing, 'uploads/circuit', 1200, 800);
            $newImagePath = 'uploads/circuit/' . $imageName;

            // Gambar lama tidak dihapus, lihat update().

            $this->masterCircuitService->update($circuit, ['image_path' => $newImagePath]);

            return ResponseHelper::success(
                ['image_path' => $newImagePath, 'image_url' => asset($newImagePath)],
                'Drawing uploaded successfully'
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            $errors = [];
            foreach ($e->errors() as $field => $messages) {
                $errors[$field] = $messages[0];
            }
            return response()->json(['success' => false, 'message' => 'Validation failed', 'errors' => $errors], 422);
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 422);
        }
    }

    public function removeByConveyor(Request $request)
    {
        try {
            $request->validate([
                'area_id' => 'required|exists:master_area,id',
                'family' => 'required|string|max:255',
                'conveyor_id' => 'required|exists:master_conveyor,id',
                'type' => 'nullable|string|in:' . implode(',', CircuitType::values()),
                'machine' => 'nullable|string|max:100',
            ]);

            $conveyor = MasterConveyor::findOrFail($request->conveyor_id);
            if ((int) $conveyor->master_area_id !== (int) $request->area_id) {
                return ResponseHelper::error('The selected conveyor does not belong to the selected area', 422);
            }

            $type = $request->input('type') ?: null;
            $machine = $request->input('machine') ?: null;
            $deleted = $this->masterCircuitService->deleteByFilters([
                'conveyor_id' => $conveyor->id,
                'family' => $request->input('family'),
                'type' => $type,
                'machine' => $machine,
            ]);

            $scope = "family {$request->input('family')} on the selected conveyor"
                . ($type ? ", type {$type}" : '')
                . ($machine ? ", machine {$machine}" : '');
            return ResponseHelper::success([
                'count' => $deleted
            ], "Successfully deleted {$deleted} Circuit record(s) for {$scope}");
        } catch (\Exception $e) {
            return ResponseHelper::error($e->getMessage(), 500);
        }
    }
}
