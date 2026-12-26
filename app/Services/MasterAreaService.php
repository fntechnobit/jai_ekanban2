<?php

namespace App\Services;

use App\Models\MasterArea;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;

class MasterAreaService
{
    public function getAll()
    {
        return MasterArea::select('master_area.*');
    }

    public function getDatatable()
    {
        $data = $this->getAll();

        return DataTables::of($data)
            ->addIndexColumn()
            ->addColumn('pindah_label', function ($row) {
                return $row->pindah_v3_at
                    ? '<span class="badge bg-warning text-dark" title="Terkunci di v2 sejak ' . $row->pindah_v3_at->format('d-m-Y H:i') . '">Pindah ke v3</span>'
                    : '<span class="badge bg-success">Di v2</span>';
            })
            ->addColumn('action', function ($row) {
                /** @var \App\Models\User|null $currentUser */
                $currentUser = Auth::user();
                $actions = '<div class="btn-group" role="group">';
                $hasActions = false;

                if ($currentUser && $currentUser->hasMenuPermission('master_area', 'can_update')) {
                    $actions .= '<button type="button" class="btn btn-soft-primary btn-sm btn-edit" data-id="' . $row->id . '" title="Edit"><i class="ti ti-pencil"></i></button>';
                    $hasActions = true;
                }

                if ($currentUser && $currentUser->hasMenuPermission('master_area', 'can_delete')) {
                    $actions .= '<button type="button" class="btn btn-soft-danger btn-sm btn-delete" data-id="' . $row->id . '" title="Delete"><i class="ti ti-trash"></i></button>';
                    $hasActions = true;
                }

                if ($currentUser && $currentUser->isAdmin()) {
                    $pindah = (bool) $row->pindah_v3_at;
                    $actions .= '<button type="button" class="btn btn-soft-' . ($pindah ? 'success' : 'warning') . ' btn-sm btn-pindah" data-id="' . $row->id
                        . '" data-area="' . e($row->area) . '" data-pindah="' . ($pindah ? 0 : 1) . '" title="' . ($pindah ? 'Buka kunci area' : 'Kunci: area pindah ke v3')
                        . '"><i class="ti ti-lock' . ($pindah ? '-open' : '') . '"></i></button>';
                    $hasActions = true;
                }

                $actions .= '</div>';
                return $hasActions ? $actions : '-';
            })
            ->rawColumns(['pindah_label', 'action'])
            ->make(true);
    }

    public function create(array $data)
    {
        $data['created_by'] = Auth::id();
        return MasterArea::create($data);
    }

    public function update(MasterArea $masterArea, array $data)
    {
        $data['updated_by'] = Auth::id();
        $masterArea->update($data);
        return $masterArea;
    }

    public function delete(MasterArea $masterArea)
    {
        $masterArea->deleted_by = Auth::id();
        $masterArea->save();
        $masterArea->delete();
        return true;
    }

    /**
     * Kunci atau buka kunci area yang pindah ke e-Kanban v3 (lihat AreaPindah).
     *
     * Baris area dikunci FOR UPDATE: verifikasi, addition, dan defect yang sedang berjalan di area ini
     * selesai lebih dulu. Sesudah method ini kembali, tidak ada lagi yang menulis data area itu di sini,
     * kecuali status printed dari tiket yang sudah terlanjur dikirim ke printer.
     */
    public function kunciPindah($id, bool $pindah): MasterArea
    {
        return DB::transaction(function () use ($id, $pindah) {
            $area = MasterArea::whereKey($id)->lockForUpdate()->firstOrFail();

            if ((bool) $area->pindah_v3_at !== $pindah) {
                $area->forceFill([
                    'pindah_v3_at' => $pindah ? now() : null,
                    'pindah_v3_by' => $pindah ? Auth::id() : null,
                ])->save();

                Log::warning($pindah ? 'Area dikunci: pindah ke v3' : 'Kunci area dibuka: kembali ke v2', [
                    'area'    => $area->area,
                    'user_id' => Auth::id(),
                ]);
            }

            return $area;
        });
    }

    public function findById($id)
    {
        return MasterArea::findOrFail($id);
    }
}
