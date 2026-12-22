<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Salinan data master yang tercetak di tiket kanban.
 *
 * Tiket dulu membaca hampir semua kolomnya langsung dari master saat dicetak, sehingga
 * mengubah master (mesin, terminal, alamat, gambar, ...) ikut mengubah tiket yang sudah
 * di-generate — juga saat print ulang. Sejak kolom ini ada, generate menyimpan salinan
 * kolom master yang dicetak dan kanban menunjuk ke salinan itu. Master tetap boleh
 * diedit; perubahannya berlaku untuk generate berikutnya.
 *
 * Satu baris per versi isi (unik per master + hash isi), jadi ribuan kanban dengan master
 * yang sama berbagi satu salinan. Isinya JSON karena daftar kolom tiket panjang dan
 * berbeda per jenis; lihat KanbanSnapshotService untuk daftar kolomnya.
 *
 * snapshot_id sengaja tanpa index dan ditambah di akhir tabel: tabel kanban berisi jutaan
 * baris, dan kolom ini hanya dibaca lewat join ke primary key salinan.
 * Kanban lama (snapshot_id kosong) tetap membaca master seperti sebelumnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->buatTabel('kanban_snapshot_circuit', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_circuit_id');
            $table->char('hash', 64)->comment('sha256 dari isi data');
            $table->longText('data')->comment('JSON kolom master yang dicetak di tiket');
            $table->timestamp('created_at')->nullable();

            $table->unique(['master_circuit_id', 'hash'], 'uq_snapshot_circuit');
        });

        $this->buatTabel('kanban_snapshot_shikake', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_shikake_id');
            $table->char('hash', 64)->comment('sha256 dari isi data');
            $table->longText('data')->comment('JSON kolom master yang dicetak di tiket');
            $table->timestamp('created_at')->nullable();

            $table->unique(['master_shikake_id', 'hash'], 'uq_snapshot_shikake');
        });

        // Diperiksa dulu supaya migrate yang terputus bisa dijalankan ulang.
        if (!Schema::hasColumn('assy_schedule_circuit', 'snapshot_id')) {
            Schema::table('assy_schedule_circuit', function (Blueprint $table) {
                $table->unsignedBigInteger('snapshot_id')->nullable()
                    ->comment('kanban_snapshot_circuit.id; kosong = kanban lama, tiket membaca master');
            });
        }

        if (!Schema::hasColumn('assy_schedule_shikake', 'snapshot_id')) {
            Schema::table('assy_schedule_shikake', function (Blueprint $table) {
                $table->unsignedBigInteger('snapshot_id')->nullable()
                    ->comment('kanban_snapshot_shikake.id; kosong = kanban lama, tiket membaca master');
            });
        }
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
        Schema::table('assy_schedule_shikake', function (Blueprint $table) {
            $table->dropColumn('snapshot_id');
        });

        Schema::table('assy_schedule_circuit', function (Blueprint $table) {
            $table->dropColumn('snapshot_id');
        });

        Schema::dropIfExists('kanban_snapshot_shikake');
        Schema::dropIfExists('kanban_snapshot_circuit');
    }
};
