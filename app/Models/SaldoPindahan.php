<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Sisa saldo generate per CO dari listing yang sudah diarsip (tutup buku bulanan).
 *
 * Saat arsip, listing satu conveyor × assy yang dihapus beserta jadwalnya diringkas menjadi
 * satu baris: qty = qty listing − qty jadwal terkunci yang ikut dihapus. SaldoService
 * memperlakukannya sebagai sumber paling tua di FIFO; jadwal yang mengambil darinya
 * menyimpan saldo_pindahan_id, sehingga saldonya dihitung masuk − keluar seperti listing.
 *
 * @property int    $id
 * @property int    $conveyor_id
 * @property string $assy
 * @property int    $qty
 * @property \Carbon\Carbon $batas_tanggal
 */
class SaldoPindahan extends Model
{
    protected $table = 'saldo_pindahan';

    protected $fillable = [
        'conveyor_id',
        'assy',
        'assycode',
        'carline',
        'seq',
        'plt',
        'mode',
        'snp',
        'snpa',
        'qty',
        'batas_tanggal',
        'arsip_log_id',
        'asal',
    ];

    protected $casts = [
        'conveyor_id'   => 'integer',
        'qty'           => 'integer',
        'batas_tanggal' => 'date',
        'arsip_log_id'  => 'integer',
        'asal'          => 'array',
    ];
}
