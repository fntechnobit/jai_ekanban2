<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Penandatanganan permintaan QZ Tray.
 *
 * QZ Tray anonim memunculkan popup Allow untuk SETIAP perintah print, jadi
 * print per kanban berarti satu popup per kanban. Dengan sertifikat yang
 * dipercaya (override.crt di tiap PC printer) dan setiap perintah ditandatangani
 * server, popup cukup sekali per PC ("Remember this decision").
 *
 * Bila sertifikat belum dibuat (php artisan qz:generate-certificate), kedua
 * endpoint mengembalikan isi kosong dan QZ berjalan anonim seperti sebelumnya.
 */
class QzTrayController extends Controller
{
    /**
     * Sertifikat publik (PEM). ?download=1 mengunduhnya sebagai override.crt untuk
     * dipasang di folder QZ Tray PC printer.
     */
    public function certificate(Request $request)
    {
        $path = config('services.qz.certificate');
        if (!is_file($path)) {
            return response('', 200)->header('Content-Type', 'text/plain');
        }

        $pem = file_get_contents($path);

        if ($request->boolean('download')) {
            return response($pem, 200, [
                'Content-Type' => 'application/x-x509-ca-cert',
                'Content-Disposition' => 'attachment; filename="override.crt"',
            ]);
        }

        return response($pem, 200)
            ->header('Content-Type', 'text/plain')
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Installer .bat untuk IT: berisi sertifikat server ini, menyalinnya sebagai
     * override.crt ke folder QZ Tray (minta hak admin sendiri), lalu me-restart
     * QZ Tray. Cukup diunduh lalu dijalankan sekali di tiap PC printer.
     */
    public function installer()
    {
        $path = config('services.qz.certificate');
        if (!is_file($path)) {
            abort(404, 'Sertifikat QZ belum dibuat di server (php artisan qz:generate-certificate).');
        }

        $pem = trim(str_replace("\r", '', file_get_contents($path)));
        $lines = array_values(array_filter(array_map('trim', explode("\n", $pem)), 'strlen'));
        // Isi PEM hanya base64 + baris BEGIN/END: aman ditulis lewat echo di cmd.
        foreach ($lines as $line) {
            if (!preg_match('/^(-----(BEGIN|END) CERTIFICATE-----|[A-Za-z0-9+\/=]+)$/', $line)) {
                abort(500, 'Format sertifikat QZ tidak dikenali.');
            }
        }

        $fingerprint = strtoupper((string) openssl_x509_fingerprint($pem, 'sha1'));
        $checkLine = $lines[1] ?? '';
        $appUrl = (string) config('app.url');
        $generated = now()->format('d-m-Y H:i');

        $echoLines = implode("\r\n", array_map(fn ($l) => 'echo ' . $l, $lines));

        $bat = <<<BAT
@echo off
setlocal EnableExtensions
title Pasang Sertifikat QZ Tray - E-Kanban
rem =====================================================================
rem  Installer sertifikat QZ Tray untuk E-Kanban
rem  Server     : {$appUrl}
rem  Dibuat     : {$generated}
rem  SHA1       : {$fingerprint}
rem
rem  Menyalin sertifikat E-Kanban sebagai override.crt ke folder QZ Tray,
rem  lalu me-restart QZ Tray. Jalankan SEKALI di tiap PC printer
rem  (klik dua kali; akan meminta hak administrator).
rem  Bila gagal / tidak dijalankan, print tetap berjalan seperti biasa
rem  (popup Allow QZ Tray tetap muncul).
rem =====================================================================

net session >nul 2>&1
if errorlevel 1 (
    echo Meminta hak administrator...
    powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)

echo.
echo === Pasang Sertifikat QZ Tray - E-Kanban ===
echo.

set "QZDIR="
if exist "%ProgramFiles%\QZ Tray\qz-tray.exe" set "QZDIR=%ProgramFiles%\QZ Tray"
if not defined QZDIR if exist "%ProgramW6432%\QZ Tray\qz-tray.exe" set "QZDIR=%ProgramW6432%\QZ Tray"
if not defined QZDIR if exist "%ProgramFiles(x86)%\QZ Tray\qz-tray.exe" set "QZDIR=%ProgramFiles(x86)%\QZ Tray"
if not defined QZDIR (
    echo Folder QZ Tray tidak ditemukan otomatis.
    set /p "QZDIR=Ketik folder instalasi QZ Tray (contoh C:\Program Files\QZ Tray): "
)
if not defined QZDIR goto :fail
if not exist "%QZDIR%\" (
    echo Folder "%QZDIR%" tidak ada.
    goto :fail
)
echo Folder QZ Tray : %QZDIR%

if exist "%QZDIR%\override.crt" (
    copy /y "%QZDIR%\override.crt" "%QZDIR%\override.crt.bak" >nul
    echo override.crt lama dicadangkan sebagai override.crt.bak
)

(
{$echoLines}
)>"%QZDIR%\override.crt" || goto :fail

findstr /c:"{$checkLine}" "%QZDIR%\override.crt" >nul || goto :fail
echo Sertifikat terpasang: %QZDIR%\override.crt

echo Menutup QZ Tray...
powershell -NoProfile -ExecutionPolicy Bypass -Command "Get-Process | Where-Object { \$_.Path -and \$_.Path.StartsWith('%QZDIR%', [System.StringComparison]::OrdinalIgnoreCase) } | Stop-Process -Force -ErrorAction SilentlyContinue"
timeout /t 3 /nobreak >nul
echo Menjalankan QZ Tray...
if exist "%QZDIR%\qz-tray.exe" start "" explorer.exe "%QZDIR%\qz-tray.exe"

echo.
echo ============================== SELESAI ==============================
echo  1. Pastikan ikon QZ Tray muncul di taskbar. Bila belum, buka
echo     QZ Tray dari Start Menu.
echo  2. Buka halaman Print E-Kanban, klik Connect, lalu print 1 kanban.
echo  3. Di popup QZ Tray centang "Remember this decision", klik Allow.
echo  4. Nyalakan saklar "Per kanban" di halaman Print (sekali per PC).
echo =====================================================================
echo.
pause
exit /b 0

:fail
echo.
echo GAGAL memasang sertifikat. Tidak ada yang berubah pada cara print:
echo popup Allow QZ Tray tetap muncul seperti biasa.
echo.
pause
exit /b 1

BAT;

        $bat = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $bat);

        return response($bat, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="pasang-sertifikat-qz-ekanban.bat"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Tanda tangan SHA512 (base64) atas string yang dikirim QZ Tray.
     */
    public function sign(Request $request)
    {
        $toSign = (string) $request->input('request', '');
        if ($toSign === '' || strlen($toSign) > 8192) {
            return response('', 422)->header('Content-Type', 'text/plain');
        }

        $keyPath = config('services.qz.private_key');
        if (!is_file($keyPath)) {
            return response('', 200)->header('Content-Type', 'text/plain');
        }

        $key = openssl_pkey_get_private(file_get_contents($keyPath));
        if ($key === false || !openssl_sign($toSign, $signature, $key, OPENSSL_ALGO_SHA512)) {
            Log::error('QZ sign gagal: ' . (openssl_error_string() ?: 'kunci privat tidak terbaca'));
            return response('', 500)->header('Content-Type', 'text/plain');
        }

        return response(base64_encode($signature), 200)
            ->header('Content-Type', 'text/plain')
            ->header('Cache-Control', 'no-store');
    }
}
