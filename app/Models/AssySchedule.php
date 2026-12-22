<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

class AssySchedule extends Model
{
    protected $table = 'assy_schedule';

    protected $fillable = [
        'schedule',
        'conveyor_id',
        'listing_id',
        // Jadwal yang mengambil qty dari saldo pindahan (listing_id NULL), lihat SaldoPindahan.
        'saldo_pindahan_id',
        'shift',
        'assycode',
        'assy',
        'qty',
        'seq',
        'plt',
        'mode',
        'snp',
        'snpa',
        'cutoff',
        'generation_id',
        'transferred_from_date',
        'transferred_from_shift',
        'transferred_from_cutoff',
        'transferred_from_listing_id',
        'is_lock',
        'verified_at',
        'verified_by',
        'verified_capacity',
        'verified_is_overtime',
        'verified_listing_synced_at',
        'verified_listing_source',
        'verified_listing_demand',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'schedule' => 'datetime',
        'conveyor_id' => 'integer',
        'listing_id' => 'integer',
        'saldo_pindahan_id' => 'integer',
        'shift' => 'integer',
        'qty' => 'integer',
        'seq' => 'integer',
        'plt' => 'integer',
        'mode' => 'integer',
        'snp' => 'integer',
        'snpa' => 'integer',
        'cutoff' => 'integer',
        'generation_id' => 'integer',
        'transferred_from_date' => 'date',
        'transferred_from_shift' => 'integer',
        'transferred_from_cutoff' => 'integer',
        'transferred_from_listing_id' => 'integer',
        'is_lock' => 'boolean',
        'verified_at' => 'datetime',
        'verified_by' => 'integer',
        'verified_capacity' => 'integer',
        'verified_is_overtime' => 'boolean',
        'verified_listing_synced_at' => 'datetime',
        'verified_listing_demand' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    /**
     * Get the conveyor that owns the schedule
     */
    public function conveyor()
    {
        return $this->belongsTo(MasterConveyor::class, 'conveyor_id');
    }

    /**
     * Get the listing stage that owns the schedule
     */
    public function listingStage()
    {
        return $this->belongsTo(ListingStage::class, 'listing_id');
    }

    /**
     * Get the user who created the record
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the user who last updated the record
     */
    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Get the user who verified the schedule
     */
    public function verifier()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Hapus baris jadwal yang belum terkunci tanpa mengunci tabel kanban. Pemanggil harus memegang
     * kunci conveyor.
     *
     * DELETE biasa memeriksa foreign key: untuk setiap baris MariaDB mencari kanbannya, dan karena
     * tidak ada, celah di ujung index kanban terkunci sampai transaksi selesai. Id jadwal baru selalu
     * paling besar, jadi semua conveyor menambah kanban di celah yang sama itu: dua verifikasi
     * bersamaan saling mengunci (deadlock) dan salah satunya gagal. Karena itu pemeriksaannya
     * dimatikan, untuk perintah itu saja dan hanya untuk baris yang tidak dirujuk tabel lain.
     *
     * @param  iterable<int, int>  $ids
     * @param  bool  $berkanban  true: baris yang ternyata punya kanban ikut dihapus beserta kanbannya
     */
    public static function hapusRencana(iterable $ids, bool $berkanban = false): int
    {
        $terhapus = 0;

        foreach (collect($ids)->map(fn ($id) => (int) $id)->unique()->sort()->chunk(1000) as $potong) {
            $baris = $potong->values()->all();
            $cari  = fn (string $tabel, string $kolom) => DB::table($tabel)->whereIn($kolom, $baris)->distinct()->pluck($kolom)
                ->map(fn ($id) => (int) $id)->all();

            $punyaKanban = array_unique([...$cari('assy_schedule_circuit', 'assy_schedule_id'), ...$cari('assy_schedule_shikake', 'assy_schedule_id')]);
            $dirujuk     = array_unique([...$cari('kanban_balance_circuit', 'last_schedule_id'), ...$cari('kanban_balance_shikake', 'last_schedule_id')]);
            $bebas       = array_diff($baris, $punyaKanban, $dirujuk);

            if ($bebas !== [] && ($db = DB::connection()) instanceof MySqlConnection && $db->isMaria()) {
                $db->unprepared('SET STATEMENT foreign_key_checks=0 FOR DELETE FROM assy_schedule WHERE is_lock = 0 AND id IN (' . implode(',', $bebas) . ')');
                $terhapus += (int) $db->selectOne('SELECT ROW_COUNT() AS n')->n;
                $bebas = [];
            }

            $biasa = array_diff([...$bebas, ...$dirujuk, ...($berkanban ? $punyaKanban : [])], $berkanban ? [] : $punyaKanban);
            if ($biasa !== []) {
                $terhapus += static::whereIn('id', array_unique($biasa))->where('is_lock', 0)->delete();
            }
        }

        return $terhapus;
    }
}
