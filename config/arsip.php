<?php

/*
 * Arsip data 1 bulan (kanban:archive). Lihat ArsipService dan
 * docs/SIMULASI_GENERATE_KANBAN_PER_CO/rencana.html#arsip.
 */
return [
    // Arsip menghapus data dari database (sesudah file arsipnya dibuat dan dicek). Mati
    // sampai dinyalakan sengaja di .env, sesudah file arsip pertama (pratinjau/uji) terbukti
    // bisa dipulihkan. Pratinjau tetap bisa dipakai walau mati.
    'aktif' => (bool) env('KANBAN_ARSIP_AKTIF', false),

    // Folder file arsip (.sql.gz). Satu file per arsip.
    'folder' => env('KANBAN_ARSIP_FOLDER', storage_path('app/arsip')),

    // Jumlah baris per DELETE saat menghapus kanban dan log, supaya lock dan undo log kecil.
    'batch' => (int) env('KANBAN_ARSIP_BATCH', 5000),

    // php.exe untuk menjalankan arsip di latar dari tombol halaman Backup. Kosong = dicari
    // otomatis (C:\xampp\php\php.exe, lalu "php" di PATH).
    'php' => env('KANBAN_ARSIP_PHP'),

    // mysqldump. Kosong = dicari otomatis di lokasi XAMPP/WAMP/PATH.
    'mysqldump' => env('MYSQLDUMP_PATH'),
];
