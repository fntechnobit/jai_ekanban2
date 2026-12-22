<?php

namespace App\Http\Controllers\Schedule;

use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Models\MasterConveyor;
use App\Services\GenerateKanbanPageService;
use App\Services\GenerateKanbanService;
use Illuminate\Http\Request;

/**
 * Halaman Generate Kanban: generate kanban per CO untuk conveyor bermode per_co.
 *
 * Membaca butuh akses menu generate_kanban. Generate, Batal, dan mengubah isian
 * hanya untuk Super Admin dan Admin; aturan itu dicek di GenerateKanbanService,
 * bukan hanya disembunyikan di layar.
 */
class GenerateKanbanController extends Controller
{
    private const KEY = '/^\d{4}-\d{2}-\d{2}\|[12]\|[1-5]$/';

    public function __construct(
        private readonly GenerateKanbanPageService $page,
        private readonly GenerateKanbanService $service,
    ) {
        $this->middleware('check.menu:generate_kanban,can_read')->only(['index', 'data', 'assyOptions']);
        $this->middleware('check.menu:generate_kanban,can_create')->only(['saveDraft', 'resetDraft', 'generate', 'cancel']);
    }

    public function index()
    {
        return view('schedule.generate_kanban.index', [
            'isAdmin' => (bool) auth()->user()?->isAdmin(),
        ]);
    }

    public function data(Request $request)
    {
        $request->validate(['date' => 'nullable|date_format:Y-m-d']);

        return ResponseHelper::success($this->page->data($request->input('date'), (bool) $request->user()->isAdmin()));
    }

    public function assyOptions(Request $request)
    {
        $data = $request->validate([
            'conveyor_id' => 'required|integer',
            'key'         => ['required', 'string', 'regex:' . self::KEY],
        ]);

        $hasil = $this->page->assyOptions((int) $data['conveyor_id'], $data['key']);

        return $hasil['success']
            ? ResponseHelper::success($hasil['data'])
            : ResponseHelper::error($hasil['message'], 422);
    }

    public function saveDraft(Request $request)
    {
        $data = $request->validate([
            'conveyor_id' => 'required|integer',
            'key'         => ['required', 'string', 'regex:' . self::KEY],
            'items'       => 'required|array|min:1',
            'items.*'     => 'required|integer|min:0',
        ]);

        if (!$this->bolehLihat((int) $data['conveyor_id'])) {
            return ResponseHelper::error('Conveyor ini di luar area Anda.', 403);
        }

        [$date, $shift, $cutoff] = $this->slot($data['key']);
        $hasil = $this->service->saveDraft((int) $data['conveyor_id'], $date, $shift, $cutoff, $data['items'], $request->user());

        return $this->balas($hasil);
    }

    public function resetDraft(Request $request)
    {
        $data = $request->validate([
            'conveyor_id' => 'required|integer',
            'key'         => ['required', 'string', 'regex:' . self::KEY],
        ]);

        if (!$this->bolehLihat((int) $data['conveyor_id'])) {
            return ResponseHelper::error('Conveyor ini di luar area Anda.', 403);
        }

        [$date, $shift, $cutoff] = $this->slot($data['key']);
        $hasil = $this->service->saveDraft((int) $data['conveyor_id'], $date, $shift, $cutoff, [], $request->user());

        return $this->balas($hasil);
    }

    public function generate(Request $request)
    {
        $data = $request->validate([
            'conveyor_id' => 'required|integer',
            'key'         => ['required', 'string', 'regex:' . self::KEY],
            'items'       => 'required|array|min:1',
            'items.*'     => 'required|integer|min:0',
            'token'       => 'required|string|max:64',
            'gen_terakhir' => 'nullable|integer|min:0',
        ]);

        if (!$this->bolehLihat((int) $data['conveyor_id'])) {
            return ResponseHelper::error('Conveyor ini di luar area Anda.', 403);
        }

        [$date, $shift, $cutoff] = $this->slot($data['key']);
        $hasil = $this->service->generate(
            (int) $data['conveyor_id'], $date, $shift, $cutoff, $data['items'], $data['token'], $request->user(),
            false, isset($data['gen_terakhir']) ? (int) $data['gen_terakhir'] : null
        );

        return $this->balas($hasil);
    }

    public function cancel(Request $request)
    {
        $data = $request->validate([
            'conveyor_id'   => 'required|integer',
            'generation_id' => 'required|integer',
        ]);

        if (!$this->bolehLihat((int) $data['conveyor_id'])) {
            return ResponseHelper::error('Conveyor ini di luar area Anda.', 403);
        }

        return $this->balas($this->service->cancel((int) $data['conveyor_id'], (int) $data['generation_id'], $request->user()));
    }

    /** Service mengunci conveyor tanpa batas area; batas area user dicek di sini. */
    private function bolehLihat(int $conveyorId): bool
    {
        return MasterConveyor::whereKey($conveyorId)->exists();
    }

    /** @return array{0:string,1:int,2:int} */
    private function slot(string $key): array
    {
        [$date, $shift, $cutoff] = explode('|', $key);

        return [$date, (int) $shift, (int) $cutoff];
    }

    private function balas(array $hasil)
    {
        if ($hasil['success']) {
            $pesan = $hasil['message'];
            unset($hasil['success'], $hasil['message']);

            return ResponseHelper::success($hasil, $pesan);
        }

        return ResponseHelper::error($hasil['message'], 422, ['code' => $hasil['code'] ?? null]);
    }
}
