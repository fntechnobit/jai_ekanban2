<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu kali Generate Kanban per CO: satu CV, satu CO rakit, satu klik.
 *
 * Baris assy_schedule, kanban circuit/shikake, dan ledger kanban_generation_log yang
 * dibuatnya menyimpan generation_id, sehingga satu generate bisa dibatalkan utuh
 * (lihat GenerateKanbanService::cancel) dan nomor issue dihitung per generate.
 *
 * @property int    $id
 * @property int    $conveyor_id
 * @property \Carbon\Carbon $schedule_date
 * @property int    $shift
 * @property int    $cutoff
 * @property array|null $warnings
 */
class KanbanGeneration extends Model
{
    protected $table = 'kanban_generation';

    protected $fillable = [
        'conveyor_id',
        'schedule_date',
        'shift',
        'cutoff',
        'print_date',
        'print_shift',
        'print_cutoff',
        'qty_total',
        'circuit_count',
        'shikake_count',
        'warnings',
        'request_token',
        'created_by',
    ];

    protected $casts = [
        'schedule_date' => 'date',
        'print_date'    => 'date',
        'shift'         => 'integer',
        'cutoff'        => 'integer',
        'print_shift'   => 'integer',
        'print_cutoff'  => 'integer',
        'qty_total'     => 'integer',
        'circuit_count' => 'integer',
        'shikake_count' => 'integer',
        'warnings'      => 'array',
        'created_by'    => 'integer',
    ];

    public function conveyor()
    {
        return $this->belongsTo(MasterConveyor::class, 'conveyor_id');
    }

    public function schedules()
    {
        return $this->hasMany(AssySchedule::class, 'generation_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
