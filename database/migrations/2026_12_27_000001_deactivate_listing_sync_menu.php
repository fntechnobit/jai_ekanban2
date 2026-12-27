<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Halaman System > Synchronize List Assy dihapus. Penggantinya tombol Generate
 * di Assy Scheduler dan Schedule Verification, yang memakai ListingSyncService yang sama.
 *
 * Menunya hanya dinonaktifkan, bukan dihapus, supaya kode versi sebelumnya (yang memeriksa
 * hak listing_sync) tetap berjalan bila server dikembalikan. Bisa dijalankan ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('menus')->where('code', 'listing_sync')->update(['is_active' => 0]);
    }

    public function down(): void
    {
        DB::table('menus')->where('code', 'listing_sync')->update(['is_active' => 1]);
    }
};
