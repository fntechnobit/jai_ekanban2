<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Generate kanban per CO (tahap 2).
 *
 * Hanya menambah kolom dan tabel; arti kolom yang ada tidak berubah, sehingga
 * conveyor yang masih memakai verifikasi lama tetap berjalan seperti sebelumnya.
 *
 *  - master_conveyor.generate_mode   verifikasi | per_co, dipilih per conveyor
 *  - kanban_generation               satu baris per generate (batal, nomor issue, klik ganda)
 *  - generation_id                   di assy_schedule, kanban, dan ledger
 *  - kanban_generation_log           kunci unik lama (satu baris per shift) diganti
 *                                    menjadi satu baris per generate
 *  - generate_draft                  isian manual qty sampai CO itu di-generate
 *
 * Kolom tambahan di tabel kanban sengaja tanpa indeks dan ditaruh di akhir tabel,
 * supaya ALTER pada 1,4 juta baris berjalan instan.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Setiap langkah diperiksa dulu supaya migrate yang terputus bisa dijalankan ulang.
        if (!Schema::hasColumn('master_conveyor', 'generate_mode')) {
            Schema::table('master_conveyor', function (Blueprint $table) {
                $table->string('generate_mode', 16)->default('verifikasi')->after('shift_start')
                    ->comment('verifikasi = Schedule Verification; per_co = Generate Kanban per CO');
            });
        }
        if (!Schema::hasColumn('master_conveyor', 'generate_mode_since')) {
            Schema::table('master_conveyor', function (Blueprint $table) {
                $table->timestamp('generate_mode_since')->nullable()->after('generate_mode')
                    ->comment('Awal shift saat mode terakhir dipindah; saldo per CO dihitung dari listing sejak tanggal ini');
            });
        }

        $this->buatTabel('kanban_generation', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('conveyor_id');
            // CO rakit yang diisi
            $table->date('schedule_date');
            $table->unsignedTinyInteger('shift');
            $table->unsignedTinyInteger('cutoff');
            // Jadwal print saat generate (CO rakit 2 langkah sebelumnya); null = sebelum urutan dimulai
            $table->date('print_date')->nullable();
            $table->unsignedTinyInteger('print_shift')->nullable();
            $table->unsignedTinyInteger('print_cutoff')->nullable();
            $table->integer('qty_total')->default(0);
            $table->integer('circuit_count')->default(0);
            $table->integer('shikake_count')->default(0);
            // Peringatan kapasitas yang dilewati saat generate (JSON)
            $table->text('warnings')->nullable();
            // Token permintaan dari halaman: klik ganda tidak membuat generate kedua
            $table->string('request_token', 64)->unique();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['conveyor_id', 'schedule_date', 'shift', 'cutoff'], 'idx_generation_slot');

            $table->foreign('conveyor_id')->references('id')->on('master_conveyor')->onDelete('cascade');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('set null');
        });

        if (!Schema::hasColumn('assy_schedule', 'generation_id')) {
            Schema::table('assy_schedule', function (Blueprint $table) {
                $table->unsignedBigInteger('generation_id')->nullable()->after('cutoff');
            });
        }
        if (!Schema::hasIndex('assy_schedule', 'idx_assy_schedule_generation')) {
            Schema::table('assy_schedule', function (Blueprint $table) {
                $table->index('generation_id', 'idx_assy_schedule_generation');
            });
        }

        // Instan: kolom di akhir tabel tanpa indeks. Batal mencari kanban lewat
        // assy_schedule_id yang sudah berindeks.
        foreach (['assy_schedule_circuit', 'assy_schedule_shikake'] as $tabel) {
            if (!Schema::hasColumn($tabel, 'generation_id')) {
                DB::statement("ALTER TABLE {$tabel} ADD COLUMN generation_id BIGINT UNSIGNED NULL");
            }
        }

        if (!Schema::hasColumn('kanban_generation_log', 'generation_id')) {
            Schema::table('kanban_generation_log', function (Blueprint $table) {
                $table->unsignedBigInteger('generation_id')->nullable()->after('conveyor_id');
            });
        }
        if (!Schema::hasColumn('kanban_generation_log', 'cutoff')) {
            Schema::table('kanban_generation_log', function (Blueprint $table) {
                $table->unsignedTinyInteger('cutoff')->nullable()->after('shift');
            });
        }

        // Kunci unik lama juga menjadi indeks foreign key conveyor_id, jadi indeks
        // pengganti dengan kolom yang sama dibuat lebih dulu. Satu shift kini bisa
        // berisi beberapa generate; verifikasi lama tetap satu baris per shift lewat
        // record() (updateOrCreate dengan generation_id kosong).
        if (!Schema::hasIndex('kanban_generation_log', 'idx_generation_group')) {
            Schema::table('kanban_generation_log', function (Blueprint $table) {
                $table->index(['conveyor_id', 'item_type', 'master_id', 'schedule_date', 'shift'], 'idx_generation_group');
            });
        }
        if (Schema::hasIndex('kanban_generation_log', 'unique_generation_group')) {
            Schema::table('kanban_generation_log', function (Blueprint $table) {
                $table->dropUnique('unique_generation_group');
            });
        }
        if (!Schema::hasIndex('kanban_generation_log', 'uq_generation_item')) {
            Schema::table('kanban_generation_log', function (Blueprint $table) {
                $table->unique(['generation_id', 'item_type', 'master_id'], 'uq_generation_item');
            });
        }

        $this->buatTabel('generate_draft', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('conveyor_id');
            $table->date('schedule_date');
            $table->unsignedTinyInteger('shift');
            $table->unsignedTinyInteger('cutoff');
            $table->string('assy', 100);
            $table->integer('qty')->default(0);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['conveyor_id', 'schedule_date', 'shift', 'cutoff', 'assy'], 'uq_generate_draft');

            $table->foreign('conveyor_id')->references('id')->on('master_conveyor')->onDelete('cascade');
            $table->foreign('updated_by')->references('id')->on('users')->onDelete('set null');
        });
    }

    /**
     * Buat tabel baru. DDL MariaDB tidak bisa di-rollback dan Laravel menambahkan index/foreign key
     * lewat pernyataan terpisah, jadi migrate yang terputus bisa meninggalkan tabel setengah jadi.
     * Tabel yang masih kosong dibuat ulang; yang sudah berisi berarti langkah ini pernah selesai.
     */
    private function buatTabel(string $tabel, \Closure $isi): void
    {
        if (Schema::hasTable($tabel)) {
            if (DB::table($tabel)->exists()) {
                return;
            }
            Schema::drop($tabel);
        }

        Schema::create($tabel, $isi);
    }

    public function down(): void
    {
        Schema::dropIfExists('generate_draft');

        // Baris ledger per generate harus dihapus dulu, kalau tidak kunci unik lama gagal dibuat.
        DB::table('kanban_generation_log')->whereNotNull('generation_id')->delete();

        Schema::table('kanban_generation_log', function (Blueprint $table) {
            $table->dropUnique('uq_generation_item');
            $table->unique(['conveyor_id', 'item_type', 'master_id', 'schedule_date', 'shift'], 'unique_generation_group');
        });
        Schema::table('kanban_generation_log', function (Blueprint $table) {
            $table->dropIndex('idx_generation_group');
            $table->dropColumn(['generation_id', 'cutoff']);
        });

        DB::statement('ALTER TABLE assy_schedule_circuit DROP COLUMN generation_id');
        DB::statement('ALTER TABLE assy_schedule_shikake DROP COLUMN generation_id');

        Schema::table('assy_schedule', function (Blueprint $table) {
            $table->dropIndex('idx_assy_schedule_generation');
            $table->dropColumn('generation_id');
        });

        Schema::dropIfExists('kanban_generation');

        Schema::table('master_conveyor', function (Blueprint $table) {
            $table->dropColumn(['generate_mode', 'generate_mode_since']);
        });
    }
};
