<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu kali arsip data (kanban:archive). Lihat ArsipService.
 *
 * @property int    $id
 * @property \Carbon\Carbon $batas_tanggal
 * @property string $status   berjalan | berhasil | gagal
 * @property string|null $langkah
 * @property string|null $file
 * @property bool   $file_ok
 * @property array|null $jumlah
 * @property array|null $saldo
 */
class ArsipLog extends Model
{
    public const BERJALAN = 'berjalan';
    public const BERHASIL = 'berhasil';
    public const GAGAL    = 'gagal';

    /** Langkah sesudah data mulai dihapus: batas ini sudah berlaku walau arsipnya gagal. */
    public const LANGKAH_HAPUS = ['hapus_kanban', 'hapus_jadwal', 'selesai'];

    /** Arsip tanpa denyut selama ini dianggap mati (server restart di tengah jalan). */
    public const DENYUT_MENIT = 15;

    protected $table = 'arsip_log';

    protected $fillable = [
        'batas_tanggal',
        'status',
        'langkah',
        'file',
        'file_ok',
        'jumlah',
        'ids',
        'saldo',
        'pesan',
        'user_id',
        'mulai_at',
        'selesai_at',
        'denyut_at',
    ];

    protected $casts = [
        'batas_tanggal' => 'date',
        'file_ok'       => 'boolean',
        'jumlah'        => 'array',
        'ids'           => 'array',
        'saldo'         => 'array',
        'mulai_at'      => 'datetime',
        'selesai_at'    => 'datetime',
        'denyut_at'     => 'datetime',
    ];

    /** Arsip yang sedang berjalan (denyutnya masih baru), atau null. */
    public static function berjalan(): ?self
    {
        if (!static::tabelAda()) {
            return null;
        }

        return static::where('status', self::BERJALAN)
            ->where('denyut_at', '>=', now()->subMinutes(self::DENYUT_MENIT))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Batas arsip yang sudah berlaku ('Y-m-d'), atau null. Data sebelum tanggal ini sudah
     * (mulai) dihapus, atau sedang diarsip: sinkron SIREP tidak boleh menulis listing sebelum
     * tanggal ini lagi, dan generate sebelum tanggal ini tidak bisa dibatalkan.
     */
    public static function batasBerlaku(): ?string
    {
        if (!static::tabelAda()) {
            return null;
        }

        $batas = static::where(function ($q) {
            $q->where('status', self::BERHASIL)
                ->orWhereIn('langkah', self::LANGKAH_HAPUS)
                ->orWhere(fn ($w) => $w->where('status', self::BERJALAN)
                    ->where('denyut_at', '>=', now()->subMinutes(self::DENYUT_MENIT)));
        })->max('batas_tanggal');

        return $batas ? substr((string) $batas, 0, 10) : null;
    }

    /**
     * Dipanggil di jalur yang selalu berjalan (sinkron SIREP, generate). Selama kode sudah
     * terpasang tetapi migration-nya belum dijalankan, jalur itu tidak boleh ikut gagal.
     */
    private static function tabelAda(): bool
    {
        static $ada = null;

        return $ada ??= \Illuminate\Support\Facades\Schema::hasTable((new static())->getTable());
    }
}
