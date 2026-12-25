<?php

namespace App\Models;

use App\Models\Concerns\RestrictedByArea;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MasterConveyor extends Model
{
    use SoftDeletes, RestrictedByArea;

    protected $table = 'master_conveyor';

    /** Restricted directly by the master_area_id column. */
    protected $areaColumn = 'master_area_id';

    /**
     * `capacity` dan `overtime_capacity` diisi manual dari form atau ditarik lewat Sync SIREP.
     * `capacity_synced_at` kosong sementara kapasitasnya terisi = kapasitas diisi manual.
     * `sirep_conveyor_code` diisi bila nama di SIREP berbeda dengan nama di sini.
     */
    protected $fillable = [
        'conveyor',
        'is_active',
        'deactivated_at',
        'capacity',
        'overtime_capacity',
        'capacity_synced_at',
        'master_area_id',
        'sirep_conveyor_code',
        'pallet_qty',
        'shift_start',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    protected $casts = [
        'capacity_synced_at' => 'datetime',
        'deactivated_at'     => 'datetime',
        'is_active'          => 'boolean',
        'shift_start'        => 'integer',
    ];

    /**
     * Conveyor yang aktif di e-Kanban. Hanya conveyor inilah yang boleh
     * dijadwalkan, diverifikasi, dan dicetak kanbannya.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Siap dijadwalkan: aktif dan kapasitasnya sudah terisi. */
    public function isSchedulable(): bool
    {
        return (bool) $this->is_active && $this->hasSyncedCapacity();
    }

    /** Kapasitas sudah terisi, dari SIREP maupun manual. */
    public function hasSyncedCapacity(): bool
    {
        return (int) ($this->capacity ?? 0) > 0;
    }

    /** Nama yang dipakai mencocokkan conveyor ini dengan `name` dari API SIREP. */
    public function sirepName(): string
    {
        return trim((string) ($this->sirep_conveyor_code ?: $this->conveyor));
    }

    public function area()
    {
        return $this->belongsTo(MasterArea::class, 'master_area_id');
    }

    public function familyConveyors()
    {
        return $this->hasMany(MasterFamilyConveyor::class, 'conveyor_id');
    }

    public function families()
    {
        return $this->belongsToMany(MasterFamily::class, 'master_family_conveyor', 'conveyor_id', 'family_id');
    }

    /**
     * Get the machines associated with this conveyor
     */
    public function machines()
    {
        return $this->belongsToMany(MasterMachine::class, 'master_machine_conveyor', 'conveyor_id', 'machine_id');
    }

    /**
     * Get the machine conveyor pivot records
     */
    public function machineConveyors()
    {
        return $this->hasMany(MasterMachineConveyor::class, 'conveyor_id');
    }
}
