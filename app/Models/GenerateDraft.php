<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Isian manual qty satu assy pada satu CO rakit, sampai CO itu di-generate.
 *
 * Saran pembagian tidak disimpan (dihitung ulang setiap halaman dibuka); yang
 * disimpan hanya angka yang diubah admin, supaya tetap ada bila halaman dibuka
 * ulang atau oleh user lain. qty 0 berarti assy itu sengaja dikosongkan di CO ini.
 */
class GenerateDraft extends Model
{
    protected $table = 'generate_draft';

    protected $fillable = [
        'conveyor_id',
        'schedule_date',
        'shift',
        'cutoff',
        'assy',
        'qty',
        'updated_by',
    ];

    protected $casts = [
        'schedule_date' => 'date',
        'shift'         => 'integer',
        'cutoff'        => 'integer',
        'qty'           => 'integer',
        'updated_by'    => 'integer',
    ];
}
