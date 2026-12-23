<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Log;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Picqer\Barcode\Types\TypeCode39;

class BarcodeHelper
{
    /**
     * Semua QR dan barcode tiket dikirim sebagai data URI di dalam HTML tiket. TIDAK ADA
     * yang disimpan sebagai file. Dulu tiap kode meninggalkan satu PNG di storage/app/
     * public/cache yang tidak pernah dihapus, sampai ±1,5 juta file dalam satu folder dan
     * print ikut melambat (22-12-2026). Jangan menambahkan cache file lagi di sini.
     *
     * Kode yang sama (QR/barcode dari master berulang di tiap issue) digambar sekali per
     * permintaan. Dibatasi supaya memori tidak membengkak pada proses yang berjalan lama.
     *
     * @var array<string, string>
     */
    private static array $sudahDibuat = [];

    private const MAKS_DIINGAT = 2000;

    /**
     * QR sebagai data URI PNG.
     *
     * @return string|null null bila teks kosong / gagal dibuat
     */
    public static function generateQRCodeInline($text)
    {
        if (empty($text)) {
            return null;
        }

        try {
            return self::sekali('QR|' . $text, fn () => self::renderQrDataUri((string) $text));
        } catch (\Throwable $e) {
            Log::error('QR generation failed: ' . $e->getMessage() . ' | data: ' . $text);
            return null;
        }
    }

    private static function sekali(string $kunci, callable $buat): string
    {
        if (isset(self::$sudahDibuat[$kunci])) {
            return self::$sudahDibuat[$kunci];
        }
        if (count(self::$sudahDibuat) >= self::MAKS_DIINGAT) {
            self::$sudahDibuat = [];
        }

        return self::$sudahDibuat[$kunci] = $buat();
    }

    /** Satu-satunya tempat setting QR. */
    private static function renderQrDataUri(string $text): string
    {
        $options = new QROptions([
            'outputType' => QRCode::OUTPUT_IMAGE_PNG,
            'scale' => 5,
            'imageTransparent' => false
        ]);

        return (new QRCode($options))->render($text);
    }

    /**
     * Lebar bar sempit / lebar Code 39 dalam dot printer (1px = 1 dot @203dpi).
     *
     * Picqer hanya bisa rasio 3:1 dengan lebar bar bilangan bulat, sehingga
     * pilihannya cuma 2/6 dot (celah 2 dot tertutup dot bleed thermal) atau 3/9
     * dot (terlalu lebar untuk cell). 3/7 (rasio 2.33, masih dalam spesifikasi
     * Code 39 yaitu 2.0-3.0 dan >= 2.2 untuk X < 0.5mm) menyamai ukuran barcode
     * Code 39 referensi dari user (~0.3-0.37mm per modul): bar sempit 0.375mm
     * cukup tebal untuk tahan dot bleed, total 5 karakter ~36mm.
     * JANGAN render PNG ini lalu diperkecil/diperbesar via CSS - harus tampil 1:1.
     */
    const CODE39_NARROW = 3;
    const CODE39_WIDE = 7;

    /** Quiet zone minimum Code 39 = 10x bar sempit, disediakan oleh padding cell. */
    const CODE39_QUIET_ZONE = 30;

    /** Tinggi bar default ~11mm, sama dengan barcode Code 39 referensi user. */
    const CODE39_HEIGHT = 88;

    /**
     * Normalisasi data untuk Code 39: trim, buang tanda '*' (start/stop Code 39 -
     * kalau ikut di-encode scanner membaca stop di awal dan data jadi kosong),
     * lalu huruf besar. Mengembalikan null bila ada karakter di luar set Code 39.
     */
    public static function sanitizeCode39($data)
    {
        $clean = strtoupper(trim(trim((string) $data), '*'));
        $clean = trim($clean);

        if ($clean === '' || !preg_match('/^[A-Z0-9 .$\/+%-]+$/', $clean)) {
            return null;
        }

        return $clean;
    }

    /**
     * Lebar PNG Code 39 (dot) tanpa quiet zone, untuk menghitung lebar cell.
     * Tiap karakter = 3 bar lebar + 6 bar sempit, antar karakter dipisah 1 celah
     * sempit, ditambah karakter start/stop '*' di kedua ujung.
     */
    public static function code39Width($data, $narrow = self::CODE39_NARROW, $wide = self::CODE39_WIDE)
    {
        $clean = self::sanitizeCode39($data);
        if ($clean === null) {
            return 0;
        }

        $symbols = strlen($clean) + 2;

        return $symbols * (3 * $wide + 6 * $narrow) + ($symbols - 1) * $narrow;
    }

    /**
     * Barcode Code 39 sebagai data URI PNG, dengan lebar bar sempit/lebar sendiri.
     *
     * Pola bar diambil dari picqer (TypeCode39, modul 1 = sempit, 3 = lebar),
     * lalu digambar ulang dengan GD memakai lebar dot $narrow/$wide. PNG tidak
     * punya margin putih - quiet zone harus datang dari padding cell.
     *
     * @return string|null data URI PNG, atau null bila data kosong / tidak valid
     */
    public static function generateCode39Inline($data, $height = self::CODE39_HEIGHT, $narrow = self::CODE39_NARROW, $wide = self::CODE39_WIDE)
    {
        $clean = self::sanitizeCode39($data);
        if ($clean === null) {
            if (!empty(trim((string) $data))) {
                Log::warning('Code39: data tidak valid, barcode tidak dibuat: ' . $data);
            }
            return null;
        }

        try {
            return self::sekali(
                implode('|', ['C39', $clean, $narrow, $wide, $height]),
                fn () => self::renderCode39DataUri($clean, $height, $narrow, $wide)
            );
        } catch (\Throwable $e) {
            Log::error('Code39 generation failed: ' . $e->getMessage() . ' | data: ' . $data);
            return null;
        }
    }

    private static function renderCode39DataUri(string $clean, int $height, int $narrow, int $wide): string
    {
        $bars = (new TypeCode39())->getBarcode($clean)->getBars();
        // picqer menambahkan celah antar-karakter setelah '*' terakhir juga;
        // buang supaya PNG berakhir tepat di bar terakhir.
        if (!empty($bars) && !end($bars)->isBar()) {
            array_pop($bars);
        }

        $toDots = fn($bar) => $bar->getWidth() > 1 ? $wide : $narrow;
        $width = array_sum(array_map($toDots, $bars));

        $img = imagecreate($width, $height);
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $white);

        $x = 0;
        foreach ($bars as $bar) {
            $w = $toDots($bar);
            if ($bar->isBar()) {
                imagefilledrectangle($img, $x, 0, $x + $w - 1, $height - 1, $black);
            }
            $x += $w;
        }

        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        imagedestroy($img);

        return 'data:image/png;base64,' . base64_encode($png);
    }

    /**
     * QR kanban dan barcode mesin (Code 39) untuk tiket circuit
     *
     * @param object $circuit Circuit object with necessary fields
     * @param string $qrTextField Field name for QR code text (default: 'barcode_kanban')
     * @param string $qrFallbackField Fallback field if primary is empty (default: 'cct_no')
     * @param string $barcodeField Field name for barcode data (default: 'machine')
     * @param string $barcodeFallbackField Fallback field if primary is empty (default: 'cct_code')
     * @return void Modifies circuit object by adding qr_code_path and barcode_path properties
     */
    public static function generateCircuitBarcodes($circuit, $qrTextField = 'barcode_kanban', $qrFallbackField = 'cct_no', $barcodeField = 'barcode_mesin', $barcodeFallbackField = 'cct_code')
    {
        $qrPath = self::generateQRCodeInline(
            !empty($circuit->$qrTextField) ? $circuit->$qrTextField : ($circuit->$qrFallbackField ?? null)
        );
        if ($qrPath) {
            $circuit->qr_code_path = $qrPath;
        }

        $barcodeData = !empty($circuit->$barcodeField) ? $circuit->$barcodeField : ($circuit->$barcodeFallbackField ?? '');
        if (!empty($barcodeData)) {
            $barcodePath = self::generateCode39Inline($barcodeData, self::CODE39_HEIGHT);
            if ($barcodePath) {
                $circuit->barcode_path = $barcodePath;
                $circuit->barcode_data = self::sanitizeCode39($barcodeData);
                $circuit->barcode_width = self::code39Width($barcodeData);
            }
        }
    }
}
