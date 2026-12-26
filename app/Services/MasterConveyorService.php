<?php

namespace App\Services;

use App\Models\MasterConveyor;
use App\Models\MasterFamilyConveyor;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Yajra\DataTables\Facades\DataTables;
use App\Support\AreaPindah;

class MasterConveyorService
{
    public function getAll()
    {
        return MasterConveyor::with(['area', 'families'])->select('master_conveyor.*');
    }

    public function getDatatable($areaId = null, $familyId = null, $status = null)
    {
        $query = MasterConveyor::with(['area', 'families'])
            ->select('master_conveyor.*');

        // Filter by area
        if ($areaId) {
            $query->where('master_area_id', $areaId);
        }

        // Filter by status aktif/nonaktif
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        // Filter by family
        if ($familyId) {
            $query->whereHas('families', function ($q) use ($familyId) {
                $q->where('master_family.id', $familyId);
            });
        }

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('area_name', function ($row) {
                return $row->area ? $row->area->area : '-';
            })
            ->addColumn('family_names', function ($row) {
                return $row->families->pluck('family')->implode(', ') ?: '-';
            })
            ->addColumn('status_label', function ($row) {
                if ($row->is_active) {
                    return '<span class="badge bg-success">Aktif</span>';
                }

                $sejak = $row->deactivated_at ? ' sejak ' . $row->deactivated_at->format('d M Y') : '';

                return '<span class="badge bg-secondary" title="Nonaktif' . e($sejak)
                    . '. Tidak ikut dijadwalkan maupun diverifikasi.">Nonaktif</span>';
            })
            ->addColumn('ot_label', function ($row) {
                // Ambang pemecahan shift. Bila belum diisi, dipakai
                // normal_capacity — conveyor tetap terjadwal tetapi tanpa jatah lembur.
                if (!$row->overtime_capacity) {
                    if (!$row->capacity) {
                        return '<span class="badge bg-danger" title="Kapasitas belum diisi — conveyor ini dilewati saat generate">belum ada</span>';
                    }

                    return '<span class="text-muted">' . number_format((int) $row->capacity) . '</span>'
                        . '<br><small class="text-warning-emphasis" '
                        . 'title="Kapasitas lembur belum diisi. Sementara dipakai kapasitas normal, '
                        . 'artinya conveyor ini dianggap tanpa jatah lembur.">pakai kapasitas normal</small>';
                }

                $selisih = (int) $row->overtime_capacity - (int) ($row->capacity ?? 0);

                return '<span class="fw-semibold">' . number_format((int) $row->overtime_capacity) . '</span>'
                    . '<br><small class="text-muted">CO5 = ' . number_format(max(0, $selisih)) . '</small>';
            })
            ->addColumn('capacity_label', function ($row) {
                // Tanpa kapasitas conveyor dilewati saat generate, jadi harus terlihat jelas.
                if (!$row->hasSyncedCapacity()) {
                    return '<span class="badge bg-danger">belum ada</span>';
                }

                $over = $row->overtime_capacity ? ' <span class="text-muted">/ ' . (int) $row->overtime_capacity . ' OT</span>' : '';

                return '<span class="fw-semibold">' . (int) $row->capacity . '</span>' . $over;
            })
            ->addColumn('synced_label', function ($row) {
                if ($row->capacity_synced_at) {
                    return $row->capacity_synced_at->format('d M Y H:i');
                }

                return $row->hasSyncedCapacity()
                    ? '<span class="badge bg-info-subtle text-info-emphasis" title="Kapasitas diisi di e-Kanban, bukan dari SIREP">diisi manual</span>'
                    : '<span class="text-muted">-</span>';
            })
            ->addColumn('action', function ($row) {
                /** @var \App\Models\User|null $currentUser */
                $currentUser = Auth::user();
                $actions = '<div class="btn-group" role="group">';
                $hasActions = false;

                if ($currentUser && $currentUser->hasMenuPermission('master_conveyor', 'can_update')) {
                    $actions .= '<button type="button" class="btn btn-soft-primary btn-sm btn-edit" data-id="' . $row->id . '" title="Edit"><i class="ti ti-pencil"></i></button>'
                        . '<button type="button" class="btn btn-soft-info btn-sm btn-sirep-row" data-id="' . $row->id . '" title="Sinkron kapasitas dari SIREP"><i class="fa-solid fa-cloud-arrow-down"></i></button>';
                    $hasActions = true;
                }

                if ($currentUser && $currentUser->hasMenuPermission('master_conveyor', 'can_delete')) {
                    $actions .= '<button type="button" class="btn btn-soft-danger btn-sm btn-delete" data-id="' . $row->id . '" data-nama="' . e($row->conveyor) . '" title="Hapus"><i class="ti ti-trash"></i></button>';
                    $hasActions = true;
                }

                $actions .= '</div>';
                return $hasActions ? $actions : '-';
            })
            ->rawColumns(['status_label', 'ot_label', 'capacity_label', 'synced_label', 'action'])
            ->make(true);
    }

    public function create(array $data)
    {
        DB::beginTransaction();
        try {
            $data['created_by'] = Auth::id();

            if (!($data['is_active'] ?? true)) {
                $data['deactivated_at'] = now();
            }

            $conveyor = MasterConveyor::create($data);

            // Attach families
            if (!empty($data['family_ids'])) {
                foreach ($data['family_ids'] as $familyId) {
                    MasterFamilyConveyor::create([
                        'conveyor_id' => $conveyor->id,
                        'family_id' => $familyId,
                    ]);
                }
            }

            DB::commit();
            return $conveyor->load('families');
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function update(MasterConveyor $conveyor, array $data)
    {
        DB::beginTransaction();
        try {
            $data['updated_by'] = Auth::id();

            // Conveyor yang keluar dari area terkunci akan dikerjakan di v2 dan v3 sekaligus.
            $areaBaru = array_key_exists('master_area_id', $data) ? $data['master_area_id'] : $conveyor->master_area_id;
            if ((int) $areaBaru !== (int) $conveyor->master_area_id
                && ($tolak = AreaPindah::tolakArea($conveyor->master_area_id) ?? AreaPindah::tolakArea($areaBaru === null ? null : (int) $areaBaru))) {
                throw new \Exception('Area conveyor tidak bisa diganti. ' . $tolak);
            }

            $namaLama = trim((string) $conveyor->conveyor);
            $namaBaru = trim((string) ($data['conveyor'] ?? $namaLama));

            if ($namaBaru !== $namaLama) {
                // Nama lama adalah nama yang dikenal SIREP selama nama SIREP belum
                // tercatat. Simpan dulu supaya listing tetap bisa diambil.
                $namaSirep = array_key_exists('sirep_conveyor_code', $data)
                    ? trim((string) $data['sirep_conveyor_code'])
                    : trim((string) $conveyor->sirep_conveyor_code);

                if ($namaSirep === '') {
                    $data['sirep_conveyor_code'] = $namaLama;
                }

                // Listing disimpan dengan nama lokal; ikut diganti supaya jadwal,
                // verifikasi, dan listing manual tetap menemukan conveyor ini.
                DB::table('listing_stage')
                    ->whereRaw('TRIM(conveyor) = ?', [$namaLama])
                    ->update(['conveyor' => $namaBaru]);
            }

            if (array_key_exists('is_active', $data)) {
                $aktif = (bool) $data['is_active'];

                if ($aktif !== (bool) $conveyor->is_active) {
                    $data['deactivated_at'] = $aktif ? null : now();
                }
            }

            // Kapasitas yang diubah di sini bukan lagi nilai SIREP. Tanpa waktu sinkron ia
            // dikenali sebagai isian manual dan tidak dicentang otomatis saat sinkron.
            foreach (['capacity', 'overtime_capacity'] as $kolom) {
                if (array_key_exists($kolom, $data)
                    && (int) $data[$kolom] !== (int) $conveyor->{$kolom}) {
                    $data['capacity_synced_at'] = null;
                }
            }

            $conveyor->update($data);

            // Sync families
            if (isset($data['family_ids'])) {
                // Remove existing
                MasterFamilyConveyor::where('conveyor_id', $conveyor->id)->delete();
                
                // Add new
                foreach ($data['family_ids'] as $familyId) {
                    MasterFamilyConveyor::create([
                        'conveyor_id' => $conveyor->id,
                        'family_id' => $familyId,
                    ]);
                }
            }

            DB::commit();
            return $conveyor->load('families');
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /** Tabel yang membuat conveyor tidak boleh dihapus. Tabel yang tidak ada di versi ini dilewati. */
    private const PEMAKAI = [
        'master_circuit'         => 'Master Circuit',
        'master_shikake'         => 'Master Shikake',
        'assy_schedule'          => 'jadwal',
        'jadwal_print_item'      => 'jadwal print',
        'kanban_generation'      => 'generate kanban',
        'kanban_generation_log'  => 'riwayat kanban',
        'kanban_balance_circuit' => 'saldo circuit',
        'kanban_balance_shikake' => 'saldo shikake',
        'saldo_pindahan'         => 'saldo pindahan',
        'saldo_pembuka_arsip'    => 'arsip',
    ];

    /** @throws \DomainException bila conveyor sudah dipakai */
    public function delete(MasterConveyor $conveyor)
    {
        $dipakai = [];

        foreach (self::PEMAKAI as $tabel => $label) {
            if (!Schema::hasTable($tabel)) {
                continue;
            }

            $ada = DB::table($tabel)->where('conveyor_id', $conveyor->id)
                ->when(in_array($tabel, ['master_circuit', 'master_shikake'], true), fn ($q) => $q->whereNull('deleted_at'))
                ->exists();

            if ($ada) {
                $dipakai[] = $label;
            }
        }

        if ($dipakai) {
            throw new \DomainException(
                "Conveyor {$conveyor->conveyor} sudah dipakai di " . implode(', ', $dipakai)
                . ', jadi tidak bisa dihapus. Ubah statusnya menjadi Nonaktif lewat Edit.'
            );
        }

        $conveyor->deleted_by = Auth::id();
        $conveyor->save();
        $conveyor->delete();
        return true;
    }

    public function findById($id)
    {
        return MasterConveyor::with('families')->findOrFail($id);
    }
}
