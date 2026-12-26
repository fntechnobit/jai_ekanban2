<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Penanda area yang prosesnya sudah pindah ke e-Kanban v3 (lihat App\Support\AreaPindah). */
return new class extends Migration
{
    public function up(): void
    {
        // DDL MariaDB tidak bisa di-rollback: tiap kolom diperiksa supaya migrate yang terputus bisa diulang.
        if (!Schema::hasColumn('master_area', 'pindah_v3_at')) {
            Schema::table('master_area', function (Blueprint $table) {
                $table->timestamp('pindah_v3_at')->nullable()->comment('Terisi = area dikerjakan di e-Kanban v3 dan terkunci di sini');
            });
        }
        if (!Schema::hasColumn('master_area', 'pindah_v3_by')) {
            Schema::table('master_area', function (Blueprint $table) {
                $table->unsignedBigInteger('pindah_v3_by')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('master_area', function (Blueprint $table) {
            $table->dropColumn(['pindah_v3_at', 'pindah_v3_by']);
        });
    }
};
