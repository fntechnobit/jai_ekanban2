# Panduan untuk AI agent dan developer

Baca file ini sebelum mengubah kode, men-deploy, atau menyelidiki masalah di e-Kanban v2.

## Aplikasi

- **e-Kanban v2**: membuat dan mencetak kanban cutting (circuit) dan shikake dari listing SIREP PPC, untuk produksi wiring harness.
- Stack: Laravel 12, PHP 8.4, MariaDB. Tiket dicetak ke printer thermal lewat QZ Tray. Tiket dirender di browser dengan html2canvas lalu dikirim sebagai raster ESC/POS.
- Bahasa: teks UI, komentar kode, pesan commit, dan dokumen ditulis dalam **Bahasa Indonesia**.

## Server produksi

- Windows Server VM dengan XAMPP. Aplikasi di `C:\xampp\htdocs\ekanban2` (remote git `origin`), database `ekanban2` (MariaDB 10.4).
- `php` tidak ada di PATH server. Selalu `C:\xampp\php\php.exe artisan ...`.
- Satu server dipakai bersama aplikasi kanban v1 dan aplikasi drawing.
- Sekitar 50 PC memakai halaman Print Cutting/Shikake. Shift 1 mulai 07:00 dan shift 2 mulai 19:00. **Puncak print: 07:00–09:00 dan 19:00–20:30.** Jangan menjalankan migration, backup besar, atau perintah berat di jam itu.
- Versi yang berjalan terlihat di **footer** aplikasi (`V1.0.0 · <hash commit>`). Hash dibaca langsung dari `.git`, jadi langsung berubah setelah `git pull`.
- Server dioperasikan oleh operator yang **bukan orang IT**, dan file `.bat`/`.ps1` kemungkinan tidak boleh dijalankan di server. Beri perintah yang bisa diketik atau ditempel satu per satu, dengan penjelasan arti setiap hasilnya.
  - Di PowerShell, `sc` adalah alias `Set-Content`. Gunakan `sc.exe`.
  - `cd /d` hanya berlaku di cmd, bukan di PowerShell.
- Jangan menghapus folder berisi jutaan file lewat tombol Delete di Explorer. Gunakan `cmd /c rmdir /s /q <folder>` di luar jam kerja.

## Memperbarui server

Server **tidak** memakai `git pull`. Server dimajukan ke commit yang dipilih, karena `main` bisa berisi fitur yang sengaja belum dipasang.

- Langkah lengkap yang bisa ditempel operator ada di [CHANGELOG.md](CHANGELOG.md), bagian "Belum di-deploy". Baca juga `database/migrations` di rentang commit itu (`git log --oneline HEAD..<commit-tujuan>`).
- Selalu `artisan down` sebelum `git merge --ff-only` dan `migrate`. Tanpa itu halaman print error, karena kode baru sudah membaca kolom yang belum ada.
- Merge yang berhenti dengan `error` bisa meninggalkan sebagian berkas baru: jangan `artisan up`, jalankan `git reset --hard <commit-tujuan>` lalu lanjut ke migrate.
- Setiap blok perintah untuk operator diawali `cd C:\xampp\htdocs\ekanban2`, dan perintahnya boleh ditempel ulang.
- PowerShell tetap menjalankan baris berikutnya walau baris sebelumnya gagal. Perintah yang bergantung pada hasil sebelumnya ditulis satu baris dengan `if ($LASTEXITCODE -eq 0) { ... }`.
- **Kembali ke versi lama = kembalikan kodenya saja** (`git reset --hard <hash lama>`, `optimize:clear`, `up`). Jangan menyarankan `migrate:rollback --step=N`: bila migrate terputus, perintah itu membatalkan migration lama yang dipakai produksi. Karena itu setiap migration baru harus tetap bisa dipakai kode versi sebelumnya.
- DDL MariaDB tidak bisa di-rollback. Setiap langkah migration baru harus memeriksa dulu apakah sudah dikerjakan (`Schema::hasColumn`, `hasIndex`), supaya migrate yang terputus bisa dijalankan ulang.
- **Deploy di jam kerja: ±50 PC tetap memakai halaman versi lama sampai di-refresh.** Endpoint yang diubah harus tetap menerima permintaan halaman versi sebelumnya, dan balasannya harus tetap terbaca JS lama. Uji dengan membuka halaman di versi lama, memajukan servernya, lalu melanjutkan print, verify, dan import dari halaman itu.
- **Sesudah `optimize:clear`, halaman yang ramai harus dibuka sekali dari satu PC selagi aplikasi masih ditutup** (`down --secret`). Laravel menulis tampilan terkompilasi dan `bootstrap/cache` tanpa kunci: 50 PC yang masuk bersamaan mendapat error 500 atau halaman tanpa sebagian isinya. `view:cache` tidak menolong di Windows, karena nama berkas hasil kompilasinya berbeda.
- Waktu paling sepi: **Minggu sesudah pukul 05:00** (tidak ada print). Di hari kerja 05:00–06:30, atau 09:00–14:00 dengan pengumuman ke operator. Malam hari adalah jam kerja shift 2.

## Saat membuat commit

- Catat di `CHANGELOG.md`, entri "Belum di-deploy" paling atas, bila commit menambah migration, kunci `.env`/config, perintah artisan, dependensi composer, atau langkah manual di server.
- "Commit dan push" berarti perubahan harus sampai di branch `main` di remote GitHub (`fntechnobit/jai_ekanban2`), karena server men-deploy dari `main`. Caranya: commit di branch fitur, push branch itu, `git merge --ff-only` ke `main`, lalu push `main`.

## Aturan domain yang tidak boleh dilanggar

- **Kanban yang sudah tercetak tidak boleh dihapus atau di-generate ulang.** Kanban itu sudah beredar di lantai produksi. Koreksi dilakukan lewat Defect atau Addition.
- **Mode generate per conveyor** ada di `master_conveyor.generate_mode`:
  - `verifikasi` (default): alur lama, Schedule Verification.
  - `per_co`: Generate Kanban per CO, dari saldo SIREP, 2 CO sebelum dirakit.
  - Satu conveyor tidak pernah memakai dua jalur sekaligus. Jangan menambah fitur yang bergantung pada verifikasi untuk conveyor `per_co`.
- **Saldo assy** = saldo pindahan + listing SIREP − yang sudah di-generate. Saldo ini dihitung, tidak disimpan sebagai angka. Generate tidak boleh melebihi saldo. Rancangan arsip 1 bulan dan `saldo_pindahan` ada di `docs/SIMULASI_GENERATE_KANBAN_PER_CO/rencana.html` (bagian Arsip).
- Aturan print **CO1–CO2 dulu** berlaku per tanggal + shift, dan bisa dimatikan per area.
- **Sisa lot (`kanban_balance_*.sisa`) boleh minus.** Artinya barang kurang sebanyak itu dan ditutup kanban berikutnya. Jangan memotongnya ke 0: itu membuat stok semu dan shift berikutnya dicetak kurang.
- **Menulis sisa lot:** kunci conveyor dulu (`MasterConveyor ... lockForUpdate`), lalu baca saldonya lewat `KanbanBalanceCircuit::kunci()` / `KanbanBalanceShikake::kunci()`. Urutan lain menyebabkan deadlock dengan verifikasi, dan membaca tanpa kunci menghilangkan addition/defect.
- **Status printed disimpan sesudah QZ Tray menerima job**, dan hanya berarti job masuk antrean printer, bukan kertas sudah keluar. Kanban yang sedang dicetak ditandai per layar di `App\Support\PrintBerjalan` (tabel `cetak_berjalan`); layar lain yang akan mencetaknya diperingatkan. Aksi yang menghapus kanban harus memeriksanya di awal, dan sekali lagi dengan `sejak($ids, true)` tepat sebelum commit.
- **±50 PC menulis baris yang sama di awal shift.** Penulisan banyak baris sekaligus (`upsert`, `UPDATE ... WHERE id IN`) harus urut menurut primary key. Urutan yang berbeda-beda membuat mereka saling mengunci dan print gagal acak.
- **Menghapus baris rencana** (`assy_schedule` yang belum terkunci) lewat `AssySchedule::hapusRencana()`. `delete()` biasa mengunci ujung index kanban, dan verifikasi conveyor lain gagal karena deadlock.
- File JS milik aplikasi dimuat dengan penanda versi (`?v=`). Tanpa itu PC memakai JS lama dari cache dengan halaman baru.
- Daftar id kanban dikirim lewat POST, bukan di URL: Apache menolak alamat di atas 8.190 karakter (±500 kanban).
- Kanban dari master yang sudah dihapus tetap harus bisa dicetak. Jangan menambahkan `whereNull('deleted_at')` pada master di query print dan history.
- **QR yang unik per kanban** (`barcode_kanban`, `qrcode_shikake`) dibuat inline sebagai data URI (`BarcodeHelper::generateQRCodeInline`) dan **tidak boleh disimpan sebagai file**. QR dan barcode dari master boleh di-cache.
- Foreign key `assy_schedule.listing_id` dan kanban → `assy_schedule` memakai `ON DELETE CASCADE`. Menghapus listing atau jadwal ikut menghapus kanban.
- **Arsip 1 bulan** (`kanban:archive`, `ArsipService`): data sebelum tanggal 1 bulan lalu dipindahkan ke file `storage/app/arsip/*.sql.gz` lalu dihapus. Arsip mati sampai `KANBAN_ARSIP_AKTIF=true`.
  - Jangan menghapus listing, jadwal, kanban, ledger, atau log lama dengan cara lain. Arsip menjaga saldo pindahan, cek integritas saldo, dan Balance Report tetap benar; penghapusan manual tidak.
  - `assy_schedule.listing_id` boleh NULL: jadwal yang mengambil qty dari saldo pindahan memakai `saldo_pindahan_id`. Query yang membaca listing dari jadwal harus LEFT JOIN, dan carline diambil dengan `COALESCE(listing_stage.carline, saldo_pindahan.carline)`.
  - Sinkron SIREP tidak menulis listing bertanggal sebelum batas arsip (`ArsipLog::batasBerlaku()`), dan melewati listing SIREP yang sudah diarsip (`listing_arsip`) kecuali masih ada baris aktif dengan id SIREP yang sama. Data sebelum batas itu hanya ada di file arsip.
  - Arsip tidak pernah menghapus baris yang tidak ada di file. Data yang berubah selama arsip berjalan (kanban baru di jadwal lama, jadwal baru bertanggal lama) ditahan bersama sumbernya sampai arsip berikutnya. Pertahankan jaminan ini bila mengubah `ArsipService`.
  - Cek integritas saldo memakai `saldo_pembuka_arsip` sebagai titik awal item yang ledger lamanya diarsip. Jangan menghapus tabel itu.
  - Shift dan generate per CO sebelum batas arsip tidak bisa diverifikasi, di-unverify, atau dibatalkan; ledger-nya sudah di file arsip.
  - mysqldump di Windows harus memakai `--result-file`, bukan dibaca lewat pipe (PHP Windows membaca pipe ±50 kali lebih lambat), dan kondisi `--where` tidak boleh membandingkan kolom TIMESTAMP (mysqldump memakai UTC).

## Keamanan dan lingkungan server

- Aplikasi berada di dalam `htdocs`. `.htaccess` di akar proyek hanya melayani `public/`, halaman pembuka, dan `docs/`. Jangan menaruh rahasia di `public/` atau `docs/`.
- Tiga aplikasi Laravel berbagi satu proses Apache. `Env::disablePutenv()` di `bootstrap/app.php` mencegah isi `.env` tertukar antar permintaan. Jangan memakai `getenv()`/`putenv()`; baca konfigurasi lewat `config()`.
- Proses yang dijalankan dari Apache mewarisi variabel aplikasi lain. Beri lingkungan bersih (lihat `ArsipController::lingkunganBersih`).
- Rute yang menghapus atau menimpa data massal wajib memakai middleware `admin` atau `check.menu:<kode>`. Menyembunyikan tombol saja tidak cukup.

## Pengujian

- `phpunit` memakai SQLite `:memory:`, padahal migration memakai SQL khusus MySQL. Karena itu tes yang memakai `RefreshDatabase` gagal.
- Logika yang menyentuh database diuji dengan skrip terhadap **salinan database produksi**: restore backup ke database terpisah, misalnya `prod_ekanban2_MMDD`, lalu jalankan di dalam transaksi yang di-rollback.
- Kolom TIMESTAMP di file dump berisi waktu UTC; aplikasi memakai Asia/Jakarta.
- Untuk membuang log saat uji pakai `LOG_CHANNEL=stderr`, bukan `null`. Nilai `null` dibaca kosong, lalu Laravel menulis log darurat ke `laravel.log` untuk setiap pesan.
- Produksi memakai MariaDB 10.4.32. Uji migration, arsip, dan query berat di versi itu juga, bukan hanya di 10.6. Hasil query dengan derived table ber-`GROUP BY` yang di-join ke derived table lain bisa **salah** tergantung statistik tabel (rencana LATERAL DERIVED); pakai subquery berkorelasi. Sesudah penghapusan massal statistik tabel bisa berbunyi "0 baris" dan MariaDB memilih index sembarangan; query yang membaca tabel itu di transaksi yang sama harus menetapkan index-nya (`FORCE INDEX`). Matikan query cache saat membandingkan rencana (`SET SESSION query_cache_type = OFF`).
- Perubahan pada saldo, verifikasi, atau print diuji juga dengan beberapa proses bersamaan. ±50 PC bekerja serentak di awal shift.

## Saat menyelidiki laporan dari lapangan

- **"Kanban sudah printed padahal belum diprint":** database hanya menyimpan print terakhir. Bukti sebenarnya ada di `storage/logs/laravel.log` pada baris `EkanbanCircuit printPreview` / `markPrinted` (dan versi Shikake).
- **"Qty tidak sesuai kanban yang tercetak":** periksa berurutan (1) apakah shift itu di-unverify lalu diverifikasi ulang sesudah shift berikutnya diverifikasi (stok semu dari versi sebelum 22-12-2026), (2) selisih di `kanban:check-balance` untuk conveyor itu, (3) master shikake yang dihapus, (4) addition/defect yang disimpan saat verifikasi berjalan, (5) `print_count`: Operator tidak bisa mencetak ulang, jadi tiket yang gagal keluar di PC Operator tetap tercatat printed, (6) `print_count > 1` dengan pencetak terakhir Operator: tercetak dari dua layar sekaligus (versi sebelum tabel `cetak_berjalan`), jadi kertasnya dobel, (7) file STO yang sama di-import dua kali (`addition_log_circuit` dengan isi yang sama dalam beberapa menit, `balance_before` bukan 0).
- **Error acak "Unknown database" atau "No application encryption key", tabel print yang tiba-tiba kosong, atau mendadak diminta login:** isi `.env` tertukar antar permintaan (versi sebelum `Env::disablePutenv()`).
- **"Print lambat":** ukur dulu sisi server. Untuk satu batch biasanya kurang dari 0,5 detik. Kalau server cepat, cek PC operator, QZ Tray, dan isi folder `storage/app/public/cache`.
- **"Kanban assy/shikake tidak muncul":** cek dulu sisa lot di `kanban_generation_log` (carry-over) sebelum memeriksa master data.
- **Kasus lebih dari 1 bulan lalu:** datanya sudah diarsip. Pulihkan file arsip bulan itu (kartu Arsip Data di halaman Backup) ke database terpisah yang **kosong**, bersama backup penuh bila perlu data master.

## Dokumen penting

- [CHANGELOG.md](CHANGELOG.md): perubahan dan langkah deploy.
- `docs/SIMULASI_GENERATE_KANBAN_PER_CO/rencana.html` dan `konsep.html`: generate per CO, tahapan uji coba, arsip 1 bulan.
- `docs/ALUR_BISNIS_DAN_ATURAN_JADWAL_KANBAN.md`: alur bisnis dan aturan jadwal.
- `DEPLOYMENT_GUIDE.md`: paket deploy Januari 2026 (riwayat, sudah lama).
