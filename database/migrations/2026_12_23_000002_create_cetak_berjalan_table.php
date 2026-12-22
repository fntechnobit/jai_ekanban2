<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Penanda "kanban ini sedang dicetak" (App\Support\PrintBerjalan), berlaku 15 menit. */
return new class extends Migration
{
    public function up(): void
    {
        // Isinya hanya penanda 15 menit, jadi selalu aman dibuat ulang bila migrate pernah terputus.
        Schema::dropIfExists('cetak_berjalan');

        Schema::create('cetak_berjalan', function (Blueprint $table) {
            // "circuit-<assy_schedule_id>-<master_id>". ascii_bin: urutannya sama dengan ksort() di PHP
            // (SQLite di unit test sudah membandingkan per byte dan tidak mengenal nama itu).
            $grup = $table->string('grup', 60)->primary();
            if (DB::getDriverName() !== 'sqlite') {
                $grup->charset('ascii')->collation('ascii_bin');
            }
            $table->unsignedBigInteger('assy_schedule_id')->index('idx_cetak_berjalan_jadwal');
            // Layar (halaman browser) yang mencetaknya.
            $table->string('layar', 40);
            $table->dateTime('mulai');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cetak_berjalan');
    }
};
