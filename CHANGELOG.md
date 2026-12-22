# Catatan perubahan dan langkah deploy

Dibaca setiap kali server produksi diperbarui.

**Cara server diperbarui.** Server produksi (Windows, XAMPP, `C:\xampp\htdocs\ekanban2`, remote `origin`) **tidak** memakai `git pull`. Server dimajukan ke commit yang dipilih supaya fitur yang belum siap tidak ikut terbawa. Perintahnya ada di **Langkah deploy** pada entri "Belum di-deploy", dan harus diikuti dari langkah 1: memasang kode tanpa menutup aplikasi dan tanpa migration membuat semua halaman print error.

`php` tidak ada di PATH server. Selalu panggil `C:\xampp\php\php.exe artisan ...` dari folder `C:\xampp\htdocs\ekanban2`.

**Cara memakai file ini**

1. Cari entri yang memuat hash yang sedang berjalan (lihat juga footer aplikasi: `V1.0.0 · <hash>`).
2. Semua entri di atasnya adalah perubahan yang akan masuk. Bandingkan dengan daftar `git log --oneline HEAD..HASH` (HASH = commit tujuan).
3. Jalankan **Langkah deploy** dan **Cek sesudah deploy** untuk commit-commit itu.
4. Pindahkan commit yang sudah terpasang ke entri "Di-deploy <tanggal>" lewat commit berikutnya.

Developer dan AI agent: setiap commit yang menambah migration, kunci `.env`/config, perintah artisan, dependensi composer, atau langkah manual **wajib** dicatat di entri "Belum di-deploy" paling atas.

---

## Belum di-deploy: commit sesudah `f3c6aad` (dicatat 22 Des 2026)

### Ringkasan

| Commit | Tanggal | Perubahan | Tindakan saat deploy |
|---|---|---|---|
| `732d1fe` | 20 Des | Print per kanban dengan sertifikat QZ Tray (opsional per PC) | Opsional: sertifikat QZ. Saklar "Per kanban" mati secara default |
| `477d006` | 22 Des | Addition menampilkan Balance Sekarang | — |
| `421f090` | 22 Des | Tiket dan daftar print memakai lot kanban saat generate, bukan lot master | — |
| `1d39c45` | 22 Des | Print Cutting: rentang tanggal, Semua Shift, Cut Off multi pilihan | — |
| `f075c20` | 22 Des | Verify ulang dan unverify tidak lagi menghapus kanban yang sudah tercetak | — |
| `a4848d2` | 22 Des | Generate Kanban per CO tahap 1–3, berdampingan dengan Schedule Verification | **Migration** (3), menu baru |
| `df5803f` | 22 Des | Persiapan uji coba per CO (tahap 4): Balance Report, `kanban:cek-per-co` | — |
| `fb70f7a` | 22 Des | Dokumen: arsip 1 bulan dengan saldo pindahan | — |
| `2675fea` | 22 Des | QR kanban dibuat langsung di HTML tiket, tidak lagi disimpan sebagai file | — |
| `03d6524` | 22 Des | `.env` dan berkas proyek tidak bisa diunduh lewat browser; `.env` antar aplikasi tidak lagi tertukar | Cek 2 di bawah |
| `ea5c71f` | 22 Des | Import master menolak qty kosong, ekspor Excel hemat memori, cache QR/barcode aman | — |
| `da604c4`, `bc30cd4` | 22 Des | Menu Schedule Verification hilang sendiri bila semua conveyor aktif sudah memakai Generate per CO | — |
| `a7ba548` | 22 Des | **Arsip data 1 bulan dengan saldo pindahan**, dan **perbaikan hasil pemeriksaan semua alur** (qty, print, akses, sinkron) | **Migration** (2). Arsip **mati** sampai diaktifkan (lihat bawah). Baca "Yang berubah bagi operator" |
| `69b83fc`, `1fd5a25` | 22 Des | Catatan `CHANGELOG.md`, `AGENTS.md`, `CLAUDE.md`, dokumen rencana | — |
| `a9f1fb5` | 22 Des | `kanban:check-balance` dari 75 detik menjadi 11 detik | — |
| `6464fb6` dan sesudahnya | 22 Des | Langkah deploy di jam kerja dan pemantauannya | — |

### Langkah deploy

Waktu terbaik: **saat tidak ada produksi** (Minggu sesudah pukul 05:00, atau hari libur). Di hari kerja, pilih antara 09:00 dan 14:00; hindari 06:30–09:00 dan 18:30–21:00.

**Kalau di jam kerja, sampaikan ke operator 15 menit sebelumnya:**

- Selesaikan print, verifikasi, dan import (STO maupun master) sebelum aplikasi ditutup. Tutup form Verify yang masih terbuka.
- Selama ±10 menit layar menampilkan "503 Service Unavailable". Halaman itu kembali sendiri, dan tidak perlu login ulang.
- Sesudah aplikasi terbuka, tekan **F5 sekali** di setiap PC. Kalau halamannya error atau menunya hilang, tekan F5 sekali lagi.
- Kalau muncul **"Status Print Belum Tersimpan"**, tiketnya sudah terkirim ke printer. Jangan print ulang dan jangan tutup halamannya. Tunggu aplikasi terbuka, lalu klik **Simpan Ulang Status**.
- Kalau import STO terputus, tekan F5, pilih file yang sama, lalu pilih **"Hanya N baris yang belum"**.

Sudah digladikan (22 Des, data produksi, halaman versi lama terbuka di beberapa PC): halaman yang belum di-refresh tetap bisa print dan verify di server baru, dan gambar tiketnya sama persis. Yang tidak bisa sebelum F5 hanya menyimpan Edit di Master Conveyor; formnya diam tanpa pesan.

**Tempel satu blok, lihat hasilnya, baru lanjut ke blok berikutnya.** PowerShell tetap menjalankan baris berikutnya walau baris sebelumnya gagal. Setiap blok diawali `cd`, jadi aman ditempel di jendela PowerShell yang baru.

1. **Backup database** lewat menu System → Backup Database ("Semua Data"), ±30 menit sebelum aplikasi ditutup. Di versi lama ini bisa 7 menit, dan tulisan "Sedang memproses" hilang lebih dulu. Tunggu sampai browser selesai mengunduh, lalu periksa baris terakhir berkasnya (ganti nama berkasnya):

   ```powershell
   Get-Content "$HOME\Downloads\backup_2026_xx_xx_xxxxxx.sql" -Tail 2
   ```

   Harus ada tulisan `-- Dump completed`. **Jangan lanjut sebelum itu.** Migration menunggu backup yang masih berjalan dan terlihat seperti macet.

2. **Periksa server dan ambil versi baru.** Aplikasi masih berjalan seperti biasa:

   ```powershell
   cd C:\xampp\htdocs\ekanban2
   git status --short
   git log -1 --oneline
   git fetch origin
   ```

   - `git status --short` harus kosong, atau hanya berisi baris berawalan `??`. Kalau ada baris berawalan `M`, **berhenti dan tanyakan dulu**: ada berkas yang pernah diubah langsung di server (misalnya `.htaccess`).
   - Catat hash dari `git log`. Hash itu dipakai kalau harus kembali.

3. **Tutup aplikasi:**

   ```powershell
   cd C:\xampp\htdocs\ekanban2
   C:\xampp\php\php.exe artisan down --refresh=15 --secret=cekdeploy
   ```

   Tunggu 1 menit supaya permintaan yang masih berjalan selesai.

4. **Pasang versi baru.** Ganti `HASH` dengan commit tujuan:

   ```powershell
   cd C:\xampp\htdocs\ekanban2
   git merge --ff-only HASH
   ```

   Hasilnya harus berupa daftar berkas yang berubah. Kalau muncul `fatal` atau `error`, **jangan jalankan `artisan up`**: sebagian berkas bisa sudah terganti (misalnya karena satu berkas sedang dibuka antivirus atau editor). Tutup program yang membuka folder itu, jalankan perintah ini, lalu lanjut ke langkah 5:

   ```powershell
   cd C:\xampp\htdocs\ekanban2
   git reset --hard HASH
   ```

   Hasilnya harus `HEAD is now at` diikuti hash tujuan. Kalau masih `error`, lakukan **Kembali ke versi lama** di bawah.

5. **Perbarui database.** Aplikasi masih ditutup:

   ```powershell
   cd C:\xampp\htdocs\ekanban2
   C:\xampp\php\php.exe artisan migrate --force; if ($LASTEXITCODE -eq 0) { C:\xampp\php\php.exe artisan optimize:clear } else { "BERHENTI: migrate gagal, jangan buka aplikasi" }
   ```

   - Ada 5 migration, selesai dalam beberapa detik (diuji di MariaDB 10.4.32 dengan data produksi 22 Des).
   - Kalau jendelanya tertutup atau muncul "BERHENTI", tempel blok yang sama sekali lagi. Migration melanjutkan dari langkah yang belum selesai.
   - Kalau tetap gagal, lakukan **Kembali ke versi lama** di bawah.

6. **Uji dari satu PC printer selagi PC lain masih tertutup.** Buka `http://<alamat server>/ekanban2/public/cekdeploy` (alamat yang ditampilkan langkah 3 bisa kurang `public/`), lalu login. Footer harus menampilkan hash tujuan.

   - Print satu kanban **circuit** dan satu **shikake** yang memang akan dicetak, dan pastikan QR-nya terbaca scanner. Kalau gagal, lakukan **Kembali ke versi lama** di bawah.
   - **Buka sekali** Dashboard, Verification, Generate Kanban, Print Cutting, Print Shikake, History Print Cutting, History Print Shikake, Defect Cutting, dan Defect Shikake. Jangan dilewati: halaman yang pertama kali dibuka harus disiapkan server dulu, dan kalau 50 PC membukanya bersamaan, sebagian mendapat error atau halaman tanpa menu (diuji: 9 dari 300 halaman; 0 bila satu PC membukanya lebih dulu).

7. **Buka aplikasi:**

   ```powershell
   cd C:\xampp\htdocs\ekanban2
   C:\xampp\php\php.exe artisan up
   ```

`composer install` dan `MenuSeeder` **tidak** perlu dijalankan.

Opsional, bisa kapan saja: sertifikat QZ Tray supaya popup "Allow" tidak muncul tiap print. Jalankan `cd C:\xampp\htdocs\ekanban2; C:\xampp\php\php.exe artisan qz:generate-certificate` sekali di server, lalu pasang `override.crt` di setiap PC printer lewat installer dari ikon sertifikat di halaman print. Tanpa langkah ini QZ Tray berjalan seperti sebelumnya.

### Cek sesudah deploy

1. Di PC lain, sesudah F5, footer menampilkan hash yang sama dengan `git log -1 --oneline`.
2. Buka `http://<alamat server>/ekanban2/.env` di browser. Hasilnya harus **Not Found**. Kalau isinya tampil, `.htaccess` di folder aplikasi belum berlaku.
3. `cd C:\xampp\htdocs\ekanban2; C:\xampp\php\php.exe artisan migrate:status` menunjukkan `2026_12_20_000001`–`000003` dan `2026_12_23_000001`–`000002` berstatus **Ran**.
4. Dengan akun admin, menu System → **Listing Sync** dan **Backup Database** bisa dibuka. Hak aksesnya sekarang diperiksa di server.
5. Menu Schedule → **Verification** tetap ada, dan **Generate Kanban** muncul (juga untuk Operator dan Leader FA, tetapi tombol generate hanya untuk Super Admin dan Admin). **Semua conveyor tetap memakai Schedule Verification** sampai dipindah dengan `kanban:generate-mode`. Menu Verification baru hilang sendiri bila semua conveyor aktif sudah dipindah.
6. Halaman System → Backup Database menampilkan kartu **Arsip Data** berstatus "Belum aktif".
7. Folder QR tidak lagi bertambah puluhan ribu berkas per hari. Bandingkan hasil perintah ini hari ini dan besok:

   ```powershell
   [System.IO.Directory]::GetFiles("C:\xampp\htdocs\ekanban2\storage\app\public\cache\circuit").Count
   ```

### Pemantauan sesudah deploy

1. **Cek saldo** tepat sesudah aplikasi dibuka, dan sekali lagi di akhir pemantauan. Perintah ini hanya membaca:

   ```powershell
   cd C:\xampp\htdocs\ekanban2
   C:\xampp\php\php.exe artisan kanban:check-balance --limit=1
   ```

   Catat angka **Menyimpang** dan **Stok semu** untuk CIRCUIT dan SHIKAKE. Di akhir pemantauan keduanya tidak boleh bertambah. Di data 22 Des: circuit 1.643 dan 219 item, shikake 14 dan 1 item.

2. **Print dan error** setiap jam. Isi `$sejak` dengan waktu aplikasi dibuka:

   ```powershell
   cd C:\xampp\htdocs\ekanban2
   $sejak = "2026-12-23 09:00"
   $log = Get-Content storage\logs\laravel.log -Tail 40000 | Where-Object { $_.Length -gt 20 -and $_.StartsWith("[20") -and $_.Substring(1,16) -ge $sejak }
   "Print tersimpan: " + @($log | Select-String "markPrinted").Count + " kali"
   "Error: " + @($log | Select-String "\.(ERROR|CRITICAL|EMERGENCY):").Count
   $log | Select-String "\.(ERROR|CRITICAL|EMERGENCY):" | Select-Object -Last 10 | ForEach-Object { $_.Line.Substring(0, [Math]::Min(170, $_.Line.Length)) }
   ```

   "Print tersimpan" harus terus bertambah. Di hari kerja biasa ±150–200 kali per jam antara 09:00 dan 14:00. Error yang sama dan berulang dikirim ke developer.

3. **Puncak berikutnya.** Print dan verifikasi paling ramai pukul 07:00–09:00 dan 19:00–21:00. Kalau deploy siang hari, siapkan orang yang bisa dihubungi pada puncak pertama sesudahnya.

4. **Kembali ke versi lama** bila print atau verify gagal berulang di beberapa PC sesudah F5 dan penyebabnya tidak ketemu dalam 15 menit, atau angka cek saldo bertambah.

Selama masa pantau jangan mengganti nama atau status conveyor. Versi lama tidak mengenal perubahan itu.

### Kembali ke versi lama

**Database tidak perlu dan tidak boleh dikembalikan.** Kode `f3c6aad` berjalan normal dengan tabel baru, juga bila migration baru jalan sebagian (diuji). Cukup kembalikan kodenya (HASH = commit tujuan yang tadi dipasang):

```powershell
cd C:\xampp\htdocs\ekanban2
C:\xampp\php\php.exe artisan down --refresh=15
git reset --hard HASH
git reset --hard f3c6aad
C:\xampp\php\php.exe artisan optimize:clear
C:\xampp\php\php.exe artisan up
```

- Baris `git reset --hard HASH` membersihkan berkas baru yang terlanjur terpasang sebagian. Jangan dilewati.
- `f3c6aad` adalah versi yang terpasang per 22 Des. Kalau hash yang dicatat di langkah 2 berbeda, pakai hash itu.
- Sesudah itu semua PC tekan **F5**, dan sekali lagi bila halamannya error atau menunya hilang. Halaman versi baru yang belum di-refresh menolak print ("HTTP 405"), tanpa menyimpan apa pun.
- Aturan versi lama berlaku lagi: **unverify dan Reset Penuh menghapus kanban yang sudah tercetak tanpa memperingatkan.** Jangan pakai keduanya untuk shift yang sudah dicetak.
- Menu Generate Kanban tetap tampil, tetapi halamannya tidak ada (404). Nonaktifkan lewat System → Menus.
- **Jangan** jalankan `migrate:rollback`. Dengan `--step`, perintah itu bisa membatalkan migration lama yang dipakai produksi (aturan cut off per area, area family, kolom master circuit) dan print berhenti.
- Kalau arsip sudah pernah dijalankan, atau sudah ada conveyor yang memakai Generate Kanban per CO, jangan kembali ke versi lama tanpa bertanya. Versi lama tidak mengenal batas arsip dan saldo pindahan.

### Yang berubah bagi operator

- **Unverify.** Shift yang sudah punya kanban tercetak tidak bisa di-unverify oleh operator. Shift yang kanbannya **sedang dicetak** di PC lain ditolak untuk semua akun sampai print itu selesai, paling lama 15 menit.
- **Verify dua kali ditolak.** Kalau shift sudah diverifikasi dari PC lain, layar memberi tahu dan memuat ulang. Dulu semua kanbannya diam-diam diganti nomor baru.
- **Tambahan qty sesudah kanban dicetak.** Kolom status menampilkan "N pcs belum terjadwal". Masukkan N pcs itu lewat **Listing Manual di hari berikutnya**. Kalau kanbannya belum dicetak, unverify lalu Generate.
- **Balance bisa minus** (tampil merah di Add dan Defect). Artinya barang memang kurang sebanyak itu, dan kanban berikutnya otomatis lebih banyak untuk menutupnya. Jangan ditutup lewat Addition. Dulu dipaksa 0, sehingga shift berikutnya dicetak kurang.
- **Import STO yang sama dua kali diperingatkan.** Layar menyebut kapan file itu sudah disimpan. Kalau import sebelumnya terhenti di tengah, pilih "Hanya N baris yang belum". Tidak ada peringatan bila balance-nya sudah di-reset lebih dulu.
- **Reset Balance** hanya untuk Super Admin dan Admin. Reset penuh ditolak bila ada kanban tercetak.
- **Import master** menolak baris yang Qty-nya kosong atau bukan angka.
- **Saat print,** kanban yang jadwalnya sudah disusun ulang ditolak sebelum ada yang dicetak, dan daftarnya dimuat ulang. Menutup atau me-refresh halaman di tengah print meminta konfirmasi dulu.
- **"Sedang dicetak di layar lain".** Muncul bila kanban yang dicentang sedang dicetak dari tab atau PC lain. Pilih **Batal**, kecuali yakin tiketnya belum keluar. Di Desember 2026 ada 672 kanban yang tercetak dua kali karena hal ini.

### Tindak lanjut di produksi

1. **Koreksi stok semu yang sudah terlanjur ada.** Di data 22 Des saldo tersimpan lebih besar daripada mutasinya sebanyak ±4.706 pcs. Selama belum dikoreksi, kanban conveyor itu tetap dicetak kurang.
   - **AT19 (+1.325 pcs, 166 circuit), AT7 (+156), AB1 (+150), C6:** bisa dikoreksi dengan perintah. Lihat dulu daftarnya; selisih terbesar ada di atas, lengkap dengan CCT dan mesinnya:

     ```powershell
     cd C:\xampp\htdocs\ekanban2
     C:\xampp\php\php.exe artisan kanban:check-balance --conveyor=AT19
     ```

     Hitung fisik 3–5 circuit teratas. Kalau barangnya lebih dekat ke kolom "Seharusnya" daripada "Tersimpan", jalankan koreksinya:

     ```powershell
     cd C:\xampp\htdocs\ekanban2
     C:\xampp\php\php.exe artisan kanban:check-balance --conveyor=AT19 --fix --lebih
     ```

     `--lebih` hanya menurunkan saldo yang berlebih, tidak pernah menaikkan. Item yang hitungannya diragukan dilewati.
   - **AB8 (+1.995 pcs, 75 circuit) dan AB5 (+722 pcs, 259 circuit):** harus **hitung fisik**, lalu koreksi lewat Defect. Tanggal pertama di catatannya diverifikasi tidak berurutan, jadi komputer tidak bisa memastikan angkanya.
2. **Periksa error acak yang disebabkan `.env`.** Bandingkan jumlahnya sebelum dan sesudah deploy; sesudahnya tidak boleh bertambah:

   ```powershell
   (Select-String -Path C:\xampp\htdocs\ekanban2\storage\logs\laravel.log -Pattern "Unknown database|No application encryption key").Count
   ```

3. **Aplikasi lain di server yang sama** (kanban v1, drawing) punya dua celah yang sama: `.env` bisa diunduh lewat browser, dan isinya bisa tertukar antar aplikasi. Kodenya tidak ada di repo ini, jadi perlu diperiksa terpisah.
4. **Ukuran `laravel.log`.** File ini tidak pernah dipotong sendiri. Kalau hasil perintah ini di atas 500 (MB), ganti nama filenya; aplikasi membuat yang baru:

   ```powershell
   (Get-Item C:\xampp\htdocs\ekanban2\storage\logs\laravel.log).Length / 1MB
   ```

### Mengaktifkan arsip 1 bulan (sesudah deploy, terpisah)

Arsip **menghapus data** sesudah file arsipnya dibuat dan dicek, jadi arsip sengaja **mati** sampai diaktifkan.

1. Klik **Pratinjau** di kartu Arsip Data dan periksa jumlahnya.
2. Tambahkan baris ini di `.env`, lalu jalankan `cd C:\xampp\htdocs\ekanban2; C:\xampp\php\php.exe artisan config:clear`:

   ```
   KANBAN_ARSIP_AKTIF=true
   ```

   `mysqldump` dicari otomatis di `C:\xampp\mysql\bin\mysqldump.exe`. File arsip disimpan di `storage\app\arsip`.
3. **Arsip pertama dijalankan manual, Minggu sesudah pukul 05:00:**

   ```powershell
   cd C:\xampp\htdocs\ekanban2
   C:\xampp\php\php.exe artisan kanban:archive --optimize
   ```

   - Perintah ini mengarsip data sebelum tanggal 1 bulan lalu. Di laptop uji dengan MariaDB 10.4, 940 ribu kanban circuit butuh ±9 menit. Server bisa lebih lama; biarkan jendelanya terbuka.
   - `--optimize` mengecilkan file tabel sesudah data dihapus. Cukup di arsip pertama.
   - Print, verifikasi, addition, dan defect tetap jalan selama arsip (diuji bersamaan, tidak ada yang gagal; sesekali menunggu beberapa detik). Yang ditolak hanya Generate per CO, Batal, dan ubah isian.
4. **Uji pulihkan file arsip pertama di komputer lain.** Unduh dari tabel riwayat di kartu Arsip Data, lalu pulihkan ke database **kosong**. Kalau butuh data master, pulihkan backup penuh ke database **lain**: file arsip menolak database yang tabelnya sudah ada.
5. Sesudah itu buat jadwal otomatis tiap tanggal 1 pukul 05:00, jam kerja yang paling sepi. Satu baris di PowerShell (Run as administrator):

   ```powershell
   schtasks /Create /TN "eKanban Arsip Bulanan" /SC MONTHLY /D 1 /ST 05:00 /RU SYSTEM /TR "C:\xampp\php\php.exe C:\xampp\htdocs\ekanban2\artisan kanban:archive"
   ```

   Cek jadwalnya dengan `schtasks /Query /TN "eKanban Arsip Bulanan"`. Hasil setiap arsip tampil di tabel riwayat kartu Arsip Data.
6. **Bila arsip gagal**, pesannya ada di tabel riwayat, termasuk bila arsip tidak sempat mulai. Jalankan ulang perintah yang sama. Arsip yang terhenti sesudah mulai menghapus dilanjutkan dari langkah terakhirnya, dan data yang belum diarsip tetap aman di database.

### Catatan operasional

- **22 Des 2026, ±11:00:** folder cache QR di server di-rename manual karena bulk print makin lambat sejak ±16 Des. `cache\circuit` menjadi `cache\circuit_old` (±1,5 juta file, ±6 GB di disk), dan `cache\shikake` menjadi `cache\shikake_old`. Aplikasi otomatis membuat folder baru.
- Setelah deploy dan print terbukti normal, hapus kedua folder lama **di luar jam kerja**, lewat perintah (bukan tombol Delete di Explorer, karena isinya jutaan file):

  ```powershell
  cmd /c rmdir /s /q C:\xampp\htdocs\ekanban2\storage\app\public\cache\circuit_old
  cmd /c rmdir /s /q C:\xampp\htdocs\ekanban2\storage\app\public\cache\shikake_old
  ```

  Proses ini bisa makan waktu lama. Biarkan jendelanya terbuka sampai prompt kembali.

### Rincian per commit

**`732d1fe` Print per kanban dan sertifikat QZ Tray.**
- Saklar "Per kanban" di halaman print, disimpan per PC. Mati (default) = semua tiket dikirim sebagai satu job seperti sebelumnya. Nyala = satu job per kanban, dan status printed disimpan per kanban (`kanban-bulk-print.js`).
- Penanda tangan perintah QZ ada di server (`QzTrayController`, `qz:generate-certificate`).
- Kunci config baru `services.qz`, dengan `.env` opsional `QZ_CERTIFICATE_PATH` dan `QZ_PRIVATE_KEY_PATH` (default di `storage/app/qz/`).

**`477d006` Addition.** Halaman Add Cutting/Shikake dan History Addition menampilkan Balance Sekarang di samping balance saat add.

**`421f090` Lot di tiket.** Tiket, Print, dan History Print mengambil lot dari `qty_kanban` milik kanban itu. Mengubah lot di master tidak lagi mengubah tiket lama.

**`1d39c45` Filter Print Cutting.**
- Rentang tanggal (`date_start`..`date_end`; parameter lama `date` tetap diterima), pilihan "Semua Shift", dan Cut Off multi pilihan.
- Aturan CO1–CO2 dulu dievaluasi per tanggal + shift.

**`f075c20` Verify ulang dan unverify.**
- Verify ulang shift yang punya kanban tercetak ditolak (422, `PRINTED_KANBAN`).
- Unverify ditolak untuk operator. Admin boleh melanjutkan dengan mengetik konfirmasi.
- Kekurangan sisa lot dibawa ke generate ulang (`carryDeficit`).

**`a4848d2` Generate Kanban per CO, tahap 1–3.**
- Salinan master per kanban (`kanban_snapshot_*`, `snapshot_id`): tiket menampilkan isi master saat generate.
- Sinkron conveyor SIREP hanya memperbarui kapasitas dan nama SIREP. Nama conveyor lokal bisa diubah.
- Mode per conveyor: `master_conveyor.generate_mode` (`verifikasi` | `per_co`).
- Tabel `kanban_generation` dan `generate_draft`, serta `generation_id` di jadwal, kanban, dan ledger.
- Halaman Schedule → Generate Kanban. Generate, Batal, dan ubah isian hanya untuk Super Admin dan Admin.
- Perintah baru: `php artisan kanban:generate-mode <conveyor> [per_co|verifikasi] [--date=Y-m-d] [--shift=1|2] [--apply]`. Mode default-nya `per_co`, dan tanpa `--apply` perintah ini hanya menampilkan pratinjau.

**`df5803f` Tahap 4.**
- Balance Report memasukkan ledger generate per CO ke tanggal generate dilakukan.
- Perintah baru `php artisan kanban:cek-per-co` untuk pemeriksaan harian selama uji coba (exit code 1 bila ada temuan).

**`fb70f7a` Dokumen.** Arsip 1 bulan dengan saldo pindahan di `rencana.html` dan `konsep.html`.

**`2675fea` QR kanban tanpa file.**
- QR yang unik per kanban (`barcode_kanban` circuit/shikake, `qrcode_shikake`) dikirim sebagai data URI di HTML tiket lewat `BarcodeHelper::generateQRCodeInline`. Gambarnya identik byte demi byte dengan versi file.
- QR dan barcode dari master tetap di-cache di `storage/app/public/cache`.
- Sebelumnya setiap kanban meninggalkan satu PNG (±1,5 juta file di satu folder), dan bulk print makin lambat setiap hari.

**`da604c4`, `bc30cd4` Menu Schedule Verification.**
- Menu hilang dari sidebar bila semua conveyor aktif yang punya kapasitas sudah memakai Generate per CO, dan muncul lagi bila satu saja dikembalikan ke verifikasi. Hak akses dan alamat halamannya tidak berubah.
- Conveyor aktif tanpa kapasitas tidak dihitung, karena tidak bisa dijadwalkan.

**`a7ba548` Arsip data 1 bulan dengan saldo pindahan.**
- Perintah `php artisan kanban:archive [--batas=Y-m-d] [--pratinjau] [--optimize]`, kartu **Arsip Data** di halaman Backup Database (pratinjau, tombol "Arsipkan sekarang" untuk Super Admin/Admin yang berjalan di latar, riwayat, unduh file), config `config/arsip.php`.
- Kunci `.env` baru, semuanya opsional:
  - `KANBAN_ARSIP_AKTIF` (default `false`);
  - `KANBAN_ARSIP_FOLDER` (default `storage/app/arsip`);
  - `KANBAN_ARSIP_BATCH` (default 5000);
  - `KANBAN_ARSIP_PHP` (php.exe untuk tombol; default `C:\xampp\php\php.exe`);
  - `MYSQLDUMP_PATH` (default dicari otomatis).
- Data sebelum tanggal 1 bulan lalu dipindahkan ke file `.sql.gz`, lalu dihapus per batch:
  - jumlah baris per tabel di file dicocokkan dengan database, dan file dibaca ulang sebelum dianggap lengkap;
  - yang dihapus hanya baris yang ada di file: kondisinya dibatasi id tertinggi saat arsip mulai, dan id jadwal/listing/saldo pindahan/catatan generate yang masuk file disimpan di `arsip_log`;
  - arsip yang terhenti dilanjutkan dengan file dan daftar id yang sama; kalau file-nya hilang, arsip itu ditutup dan arsip baru membuat file untuk data yang tersisa.
- Sisa saldo generate per CO dibawa sebagai `saldo_pindahan`. Saldo setiap conveyor × assy sebelum dan sesudah arsip harus sama; kalau tidak, langkah saldo dibatalkan.
- Listing yang masih dipakai jadwal sesudah batas ditahan, beserta jadwal lamanya, sampai bulan berikutnya.
- Data yang berubah selama arsip berjalan tidak menggagalkan arsip. Jadwal lama yang mendapat kanban baru, dan listing yang dipakai jadwal baru bertanggal lama, ditahan bersama semua jadwalnya sampai arsip berikutnya.
- Catatan generate dihapus paling akhir, hanya bila sudah tidak dirujuk jadwal atau ledger yang tersisa.
- Ledger diarsip sebagai awalan urutan per item. Mutasi ledger dan log addition/defect yang diarsip dilipat ke `saldo_pembuka_arsip`, sehingga cek integritas saldo, sambungan sisa lot, dan Balance Report sesudah batas tidak berubah.
- Cek integritas saldo menjumlah mutasi per item dengan subquery berkorelasi. Bentuk join ke titik awal yang memuat saldo pembuka arsip bisa membuat MariaDB memilih rencana query yang salah hitung bila statistik tabel belum dihitung (diuji: 4.281 item "menyimpang", seharusnya 1.657). Sesudah arsip, statistik tabel dihitung ulang (`ANALYZE TABLE`, beberapa detik).
- Sinkron SIREP tidak lagi menulis listing bertanggal sebelum batas arsip, dan melewati listing SIREP yang sudah diarsip lalu dipindah PPC ke tanggal baru (`listing_arsip`), supaya qty-nya tidak terhitung dua kali:
  - penanda hanya dibuat untuk listing yang sudah diproduksi (jadwal terkunci atau kanban) atau yang sisanya dibawa ke saldo pindahan; listing yang belum pernah diproduksi tetap boleh dipindah PPC;
  - penanda tidak berlaku bila masih ada baris aktif dengan id SIREP yang sama, supaya baris itu tidak terhapus sebagai "dibatalkan";
  - pemeriksaan kesegaran listing di layar verifikasi memakai saringan yang sama.
- Shift dan generate per CO sebelum batas arsip tidak bisa diverifikasi, di-unverify, atau dibatalkan, karena ledger-nya sudah di file arsip. `kanban:cek-per-co` tidak memeriksa generate sebelum batas arsip. Penyamaan saldo (Balance Reset) menunggu selama arsip berjalan.
- Saldo generate per CO tidak lagi dibatasi 3 bulan (`SaldoService::BULAN_DATA` dihapus); jumlah data dibatasi oleh arsip.
- Tiket dari saldo pindahan mencetak carline yang disimpan di saldo pindahan.
- Pratinjau arsip (query berat) hanya untuk Super Admin/Admin dan disimpan 2 menit.
- Tombol "Arsipkan sekarang" menjalankan arsip di proses latar. **Perlu dicoba sekali di server**; kalau prosesnya tidak jalan di bawah Apache, pakai perintah `kanban:archive` atau Task Scheduler.
- Langkah ledger memeriksa dirinya sendiri: hasil cek integritas setiap item sebelum dan sesudahnya harus sama; kalau beda, langkah itu dibatalkan. Baris yang diarsip dikunci lewat id, sedikit demi sedikit, sehingga verifikasi, addition, dan defect baru tidak ikut menunggu.
- Item yang titik awal saldonya diragukan tetap ditandai sesudah arsip (`saldo_pembuka_arsip.titik_ragu`), supaya tidak ikut diubah `kanban:check-balance --fix`.
- Arsip yang tidak sempat mulai (belum diaktifkan, atau kunci dari arsip yang mati) tetap tercatat di riwayat dan `laravel.log`.

**Perbaikan hasil pemeriksaan semua alur (22 Des).** Setiap butir diuji di salinan data produksi, kode lama melawan kode baru.

Qty dan saldo:
- **Unverify lalu verify tidak lagi membuat stok semu** (`KanbanGeneratorService::reverseBalanceForScheduleGroup`). Kekurangan sisa lot disimpan minus dan ditutup kanban berikutnya. Di 5 shift nyata: kode lama +558 pcs semu, kode baru 0. Batal generate per CO memakai aturan yang sama.
- **Addition dan Defect tidak lagi hilang** bila disimpan bersamaan dengan verifikasi atau dari dua PC. Conveyor lalu baris saldo dikunci sebelum dibaca (`KanbanBalanceCircuit::kunci`). Empat proses × 250 pcs: dulu masuk 250, sekarang 1.000.
- **Kanban dari Master Shikake yang sudah dihapus tetap bisa dicetak,** dicetak ulang, dan tampil di history, sama seperti circuit.
- Lot kosong di master menghentikan generate dengan pesan jelas; dulu dianggap lot 1. Import dan form menolaknya.
- Daftar verifikasi menampilkan qty yang belum terjadwal pada hari yang semua shiftnya sudah diverifikasi.
- `kanban:check-balance --fix` melewati item yang titik awalnya diragukan (dulu ikut diubah, padahal saldonya benar), dan punya pilihan `--lebih`. `--conveyor` menerima nama atau id. Selisih terbesar tampil lebih dulu, dengan CCT dan mesinnya. Pencarian barcode gandanya memakai index, sehingga pemeriksaan semua conveyor turun dari 75 detik menjadi 11 detik (MariaDB 10.4).
- Import STO (Addition dan Defect) memperingatkan bila minimal separuh isi file, atau 20 baris pertamanya, sudah disimpan 7 hari terakhir dan balance-nya belum di-reset (`App\Support\StoBerulang`). Baris yang belum tersimpan bisa di-import tersendiri. Contoh: AB8-EXT 18-12-2026, file yang sama masuk dua kali, +2.825 pcs.
- Balance minus tampil apa adanya di daftar Add dan Defect; dulu ditulis 0.
- Samakan Saldo mengunci conveyor selama berjalan. Pembatalannya ditolak bila sesudahnya sudah ada verifikasi, addition, atau defect: mengembalikan saldo lama akan membuang mutasi itu dan memakai ulang nomor urut.
- **Import master jauh lebih cepat dan aman dijalankan saat jam kerja.** File AT2 (675 circuit, 33 ribu relasi assy): dari 4 menit menjadi 5 detik, dan conveyornya hanya terkunci ±3 detik. File dibaca sebelum mengunci, dan relasi assy hanya ditulis bila berubah (`App\Imports\Concerns\SamakanAssy`). Isi databasenya sama dengan cara lama. Kalau transaksinya digugurkan database, seluruh import batal dengan pesan; dulu baris sebelum gangguan hilang diam-diam.

Print:
- Unverify dan batal generate ditolak selama tiketnya sedang dicetak, dan layar lain yang akan mencetak kanban yang sama diperingatkan (`App\Support\PrintBerjalan`, tabel baru `cetak_berjalan`). Izinnya dilepas sesudah status printed tersimpan, atau kedaluwarsa sesudah 15 menit.
- Kanban yang sudah tidak ada ditolak sebelum cetak.
- Status printed ditulis lewat PRIMARY KEY. Delapan PC bersamaan: dulu 7 gagal karena deadlock, sekarang 0.
- Izin cetak memeriksa semua kanban sekaligus (`App\Support\GrupKanban`), bukan satu per satu. Bulk print 213 kanban CO3 ke atas: dari 639 query menjadi 3. Keputusannya sama di 1.000 kumpulan kanban acak.
- Tiket diambil lewat POST. Dulu semua id ada di alamat URL, dan batch di atas ±500 kanban ditolak Apache.
- Gambar QR dan barcode master ditulis utuh. Berkas yang rusak dibuat ulang sendiri; dulu circuit itu tidak bisa dicetak sampai berkasnya dihapus manual.
- File JS halaman print diberi penanda versi, supaya PC tidak memakai versi lama dari cache browser sesudah deploy.
- Mesin milik master yang sudah dihapus tetap ada di pilihan Machine selama kanbannya masih ada.
- Gambar master lama tidak dihapus saat diganti, karena salinan master kanban lama masih memakainya.

Verifikasi dan sinkron SIREP:
- Verifikasi beberapa conveyor bersamaan tidak lagi saling mengunci (`AssySchedule::hapusRencana`). Empat verifikasi serentak: dulu 3 gagal dengan "SAVEPOINT trans2 does not exist", sekarang 0.
- Item yang diseret dari shift lain ditolak bila shift asalnya sudah diverifikasi, atau sisanya sudah diambil, dari PC lain. Dulu baris terkunci itu terhapus beserta kanbannya, atau qty yang sama terjadwal dua kali.
- Rute "hapus jadwal" lama (tidak dipakai layar mana pun) hanya menghapus jadwal yang belum diverifikasi.
- Listing yang dikirim SIREP untuk conveyor lain dilewati, supaya permintaan "B1" tidak menyimpan listing B1-J42U sebagai B1.
- Tanggal bawaan di halaman Listing Sync tidak lagi mundur sehari sebelum pukul 07:00.
- Form verifikasi yang sudah usang ditolak: shift sudah diverifikasi, atau isinya berubah.
- Satu bentrok seq di SIREP tidak lagi menghentikan sinkron semua conveyor. Hanya baris itu yang ditahan, dengan peringatan.

Generate per CO (belum dipakai di produksi):
- Listing yang dibatalkan, dinolkan, diganti assy-nya, atau dipindah ke tanggal atau conveyor lain di SIREP sesudah di-generate mengubah saldo dengan benar.
- Dua PC tidak bisa meng-generate CO yang sama; layar yang usang ditolak.
- Saran qty memperhitungkan sisa minus. Assy tanpa master diberi peringatan.
- `kanban:generate-mode` menolak pindah bila ada shift yang akan tertinggal di antara dua mode.

Keamanan dan server:
- **`.htaccess` di akar proyek** hanya melayani `public/`, halaman pembuka, dan `docs/`. Dulu `.env`, `.git`, `laravel.log`, dan file arsip bisa diunduh tanpa login.
- **`Env::disablePutenv()`** di `bootstrap/app.php`. Tanpa itu, di Apache mod_php 3–6% permintaan yang bersamaan kehilangan isi `.env` dan memakai database bawaan `laravel` (atau database aplikasi lain), sehingga halaman atau print gagal acak.
- Rute yang menghapus data massal, Samakan Saldo, Backup Database, dan Listing Sync diperiksa hak aksesnya di server, bukan hanya disembunyikan tombolnya.
- Kelima migration bisa dijalankan ulang sesudah terputus (diuji di 41 titik putus).
- `laravel.log` tidak lagi diisi satu baris per circuit setiap verifikasi.

Kecepatan:
- Ekspor Excel History Print: 12.713 baris dari 47 detik menjadi 3 detik; satu hari penuh (30 ribu baris) yang dulu gagal di batas memori kini 6 detik. Isi selnya sama.
- Dashboard: urutan join dikunci, supaya tidak pernah jatuh ke rencana query 12 detik.
- **Download Backup Database.** mysqldump menulis ke file sementara (`storage/app/backup-tmp`) dan diperiksa dulu, lalu dikirim. Backup 380 MB siap dalam ±10 detik. Kalau mysqldump gagal, halaman menampilkan pesannya; dulu browser menerima file kecil berisi teks error.

---

## Di-deploy 22 Des 2026: `f3c6aad`

- `7d9e625`: kanban tercentang di halaman lain tidak lagi ikut diprint atau ditandai diam-diam. Mengganti filter menghapus centangan, dan ada konfirmasi bila ada kanban tercentang yang tidak tampil.
- `f3c6aad`: backup database per rentang tanggal (menu System → Backup Database).

Commit sesudahnya (mulai `732d1fe`) sengaja belum dipasang.

## Di-deploy 24 Nov 2026: `cb1b95b`

Perbaikan beban CPU server (`37a9eba`, `66a66b5`, `cb1b95b`):
- Menu sidebar tidak lagi di-query untuk setiap view.
- Dashboard dibatasi 7 hari dengan cache 5 menit.
- Index `last_printed_at` (migration `2026_11_23_000001`).
- Filter tanggal SameDay.
- Jeda 60 detik sesudah sinkron gagal (`SIREP_GENERATE_FAIL_THROTTLE`).

Setting server terkait: `SIREP_GENERATE_THROTTLE=3600` di `.env`, dan `innodb_buffer_pool_size=1G` di `C:\xampp\mysql\bin\my.ini`.
