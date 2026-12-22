<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Arsip 1 bulan dengan saldo pindahan (keputusan 22-12-2026, lihat
 * docs/SIMULASI_GENERATE_KANBAN_PER_CO/rencana.html#arsip).
 *
 * - saldo_pindahan: sisa saldo per conveyor × assy dari listing yang sudah diarsip, supaya
 *   saldo generate per CO tidak hangus atau ganda saat listing dan jadwal lama dihapus.
 * - assy_schedule.saldo_pindahan_id: jadwal yang mengambil qty dari saldo pindahan. FK
 *   RESTRICT: saldo pindahan yang masih dipakai jadwal tidak bisa terhapus.
 * - assy_schedule.listing_id boleh NULL: jadwal dari saldo pindahan tidak punya listing.
 * - arsip_log: satu baris per arsip (status, file, jumlah baris, saldo sebelum/sesudah).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Setiap langkah diperiksa dulu supaya migrate yang terputus bisa dijalankan ulang.
        // saldo_pindahan tidak dibuat ulang bila assy_schedule sudah menunjuk ke sana.
        if (!Schema::hasColumn('assy_schedule', 'saldo_pindahan_id')) {
            $this->buatTabel('saldo_pindahan', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('conveyor_id');
                $table->string('assy');
                $table->string('assycode');
                // Carline listing sumber terbaru: dicetak di judul tiket shikake (dan cadangan
                // family di tiket circuit) untuk kanban yang qty-nya diambil dari saldo pindahan.
                $table->string('carline')->nullable();
                $table->integer('seq')->default(0);
                $table->integer('plt')->default(0);
                $table->integer('mode')->default(0);
                $table->integer('snp')->default(0);
                $table->integer('snpa')->default(0);
                // Boleh minus: SIREP mengurangi qty listing sesudah di-generate.
                $table->integer('qty');
                // Sumbernya listing/saldo pindahan sebelum tanggal ini.
                $table->date('batas_tanggal');
                $table->unsignedBigInteger('arsip_log_id')->nullable();
                $table->json('asal')->nullable();
                $table->timestamps();

                $table->index(['conveyor_id', 'assy'], 'idx_saldo_pindahan_cv_assy');
                $table->foreign('conveyor_id')->references('id')->on('master_conveyor')->onDelete('cascade');
            });
        }

        $this->buatTabel('arsip_log', function (Blueprint $table) {
            $table->id();
            $table->date('batas_tanggal');
            // berjalan | berhasil | gagal
            $table->string('status', 16);
            $table->string('langkah', 64)->nullable();
            $table->string('file')->nullable();
            $table->boolean('file_ok')->default(false);
            $table->json('jumlah')->nullable();
            // Id jadwal/listing/saldo pindahan/catatan generate yang masuk file arsip. Yang
            // dihapus selalu irisan daftar ini dengan yang masih memenuhi syarat, sehingga
            // tidak pernah ada baris yang terhapus tanpa salinan di file. Dikosongkan sesudah
            // arsip berhasil.
            $table->json('ids')->nullable();
            $table->json('saldo')->nullable();
            $table->text('pesan')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('mulai_at')->nullable();
            $table->timestamp('selesai_at')->nullable();
            // Diperbarui tiap batch: arsip dianggap masih berjalan selama denyutnya baru.
            $table->timestamp('denyut_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'batas_tanggal'], 'idx_arsip_log_status');
        });

        // Titik awal cek integritas saldo per item sesudah ledger dan log lamanya diarsip.
        // BalanceIntegrityService memakai baris ledger PERTAMA (urut tanggal jadwal) sebagai
        // saldo pembuka; ledger bisa dibuat tidak berurutan (jadwal 1 Des di-generate ulang
        // 7 Des), sehingga sesudah awalannya diarsip baris pertama yang tersisa bukan lagi
        // titik awal yang benar. Arsip menyimpan saldo pembuka yang sudah memuat semua mutasi
        // yang diarsip, dan cek integritas memakainya bila ada.
        $this->buatTabel('saldo_pembuka_arsip', function (Blueprint $table) {
            $table->id();
            $table->string('item_type', 16);
            $table->unsignedBigInteger('conveyor_id');
            $table->unsignedBigInteger('master_id');
            $table->integer('saldo_awal');
            // Waktu dicatat titik awal asal: addition/defect sesudah waktu ini dihitung.
            $table->timestamp('dicatat_awal')->nullable();
            $table->date('tgl_awal')->nullable();
            // Titik awal asalnya diragukan (BalanceIntegrityService::titikAwalRagu). Ledger yang
            // menunjukkannya ikut diarsip, jadi penandanya disimpan di sini.
            $table->boolean('titik_ragu')->default(false);
            $table->date('batas_tanggal');
            $table->unsignedBigInteger('arsip_log_id')->nullable();
            $table->timestamps();

            $table->unique(['item_type', 'conveyor_id', 'master_id'], 'uq_saldo_pembuka_arsip');
        });

        // Penanda listing SIREP yang sudah diarsip. Bila PPC memindahkan listing lama itu ke
        // tanggal sesudah batas arsip, sinkron tidak lagi menemukan barisnya dan akan
        // memasukkannya sebagai listing baru: qty-nya terhitung dua kali (sisanya sudah di
        // saldo pindahan). Sinkron melewati listing yang tercatat di sini.
        $this->buatTabel('listing_arsip', function (Blueprint $table) {
            $table->id();
            $table->string('source', 10);
            $table->unsignedBigInteger('id_listing');
            $table->string('conveyor')->nullable();
            $table->date('listing_date')->nullable();
            $table->unsignedBigInteger('arsip_log_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['source', 'id_listing'], 'uq_listing_arsip');
        });

        DB::statement('ALTER TABLE assy_schedule MODIFY listing_id BIGINT UNSIGNED NULL');

        if (!Schema::hasColumn('assy_schedule', 'saldo_pindahan_id')) {
            Schema::table('assy_schedule', function (Blueprint $table) {
                $table->unsignedBigInteger('saldo_pindahan_id')->nullable()->after('listing_id');
            });
        }
        if (!collect(Schema::getForeignKeys('assy_schedule'))->contains('name', 'fk_assy_schedule_saldo_pindahan')) {
            Schema::table('assy_schedule', function (Blueprint $table) {
                $table->foreign('saldo_pindahan_id', 'fk_assy_schedule_saldo_pindahan')
                    ->references('id')->on('saldo_pindahan')->onDelete('restrict');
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
        // Sesudah arsip pernah menghapus data, tabel-tabel ini tidak bisa dibuang: saldo generate
        // per CO bergantung pada saldo_pindahan, cek integritas pada saldo_pembuka_arsip, sinkron
        // SIREP pada batas di arsip_log, dan listing_id tidak bisa NOT NULL selama ada jadwal dari
        // saldo pindahan. Tolak sebelum mengubah apa pun.
        if (DB::table('saldo_pindahan')->exists()
            || DB::table('arsip_log')->where('file_ok', true)->orWhereIn('langkah', ['hapus_kanban', 'hapus_jadwal'])->exists()
            || DB::table('saldo_pembuka_arsip')->exists()
            || DB::table('assy_schedule')->whereNull('listing_id')->exists()) {
            throw new \RuntimeException('Rollback ditolak: arsip sudah pernah menghapus data. Tabel arsip menyimpan saldo '
                . 'dan batas yang masih dipakai. Kode versi lama tetap bisa berjalan dengan tabel ini.');
        }

        Schema::table('assy_schedule', function (Blueprint $table) {
            $table->dropForeign('fk_assy_schedule_saldo_pindahan');
            $table->dropColumn('saldo_pindahan_id');
        });

        // Jadwal dari saldo pindahan (listing_id NULL) harus sudah tidak ada sebelum
        // kolom ini bisa NOT NULL lagi.
        DB::statement('ALTER TABLE assy_schedule MODIFY listing_id BIGINT UNSIGNED NOT NULL');

        Schema::dropIfExists('listing_arsip');
        Schema::dropIfExists('saldo_pembuka_arsip');
        Schema::dropIfExists('arsip_log');
        Schema::dropIfExists('saldo_pindahan');
    }
};
