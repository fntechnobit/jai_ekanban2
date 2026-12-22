<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Models\ArsipLog;
use App\Services\ArsipService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Arsip data 1 bulan dari halaman Backup Database: pratinjau, jalankan (di latar), status,
 * dan unduh file arsip. Menjalankan dan mengunduh hanya untuk Super Admin dan Admin.
 */
class ArsipController extends Controller
{
    public function __construct(private readonly ArsipService $arsip)
    {
    }

    /** Status untuk kartu Arsip: aktif, batas berikutnya, arsip yang berjalan, riwayat. */
    public function status()
    {
        $berjalan = ArsipLog::berjalan();

        return response()->json([
            'aktif'        => (bool) config('arsip.aktif'),
            'batas'        => $this->arsip->batasDefault(),
            'batas_berlaku' => ArsipLog::batasBerlaku(),
            'berjalan'     => $berjalan ? $this->ringkas($berjalan) : null,
            // Tanpa kolom ids (daftar id yang besar) untuk riwayat.
            'riwayat'      => ArsipLog::orderByDesc('id')->limit(6)
                ->get(['id', 'batas_tanggal', 'status', 'langkah', 'file', 'file_ok', 'jumlah', 'saldo', 'pesan', 'mulai_at', 'selesai_at', 'denyut_at'])
                ->map(fn ($l) => $this->ringkas($l))->all(),
            'admin'        => (bool) Auth::user()?->isAdmin(),
        ]);
    }

    /** Query berat (hitung jutaan baris): hanya admin, dan hasilnya disimpan 2 menit. */
    public function pratinjau()
    {
        if (!Auth::user()?->isAdmin()) {
            return response()->json(['message' => 'Pratinjau arsip hanya untuk Super Admin dan Admin.'], 403);
        }

        $batas = $this->arsip->batasDefault();
        $data  = Cache::remember(ArsipService::CACHE_PRATINJAU . $batas, 120, function () use ($batas) {
            $r = $this->arsip->rencana($batas);

            return [
                'batas'    => $batas,
                'jumlah'   => $r['jumlah'],
                'ditahan'  => $r['ditahan'],
                'pindahan' => $r['pindahan'],
                'dihitung' => now()->format('d-m-Y H:i:s'),
            ];
        });

        return response()->json($data);
    }

    /**
     * Jalankan kanban:archive di proses latar (bisa beberapa menit; tidak boleh terikat
     * pada request browser). Kemajuannya dibaca lewat status().
     */
    public function jalankan()
    {
        $user = Auth::user();
        if (!$user?->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Arsip hanya untuk Super Admin dan Admin.'], 403);
        }
        if (!config('arsip.aktif')) {
            return response()->json(['success' => false, 'message' => 'Arsip belum diaktifkan (KANBAN_ARSIP_AKTIF di .env).'], 422);
        }
        if ($lain = ArsipLog::berjalan()) {
            return response()->json(['success' => false, 'message' => "Arsip #{$lain->id} sedang berjalan."], 422);
        }

        // Arsip yang mati mendadak meninggalkan kuncinya (paling lama 2 jam). Diperiksa di sini,
        // karena proses latar yang ditolak kunci tidak bisa memberi tahu halaman ini.
        $kunci = Cache::lock(ArsipService::KUNCI, 10);
        if (!$kunci->get()) {
            return response()->json(['success' => false, 'message' => 'Arsip sebelumnya terhenti mendadak dan kuncinya belum lepas '
                . '(paling lama 2 jam sejak arsip itu dimulai). Coba lagi nanti; arsip akan dilanjutkan.'], 422);
        }
        $kunci->release();

        $php = $this->php();
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg(base_path('artisan'))
            . ' kanban:archive --user=' . (int) $user->id;

        // Lingkungan proses dibersihkan: variabel DB_* yang ditinggalkan aplikasi lain di Apache
        // yang sama akan diwarisi proses ini dan mengalahkan .env (database yang salah).
        $latar = PHP_OS_FAMILY === 'Windows' ? 'start "" /B ' . $cmd . ' > NUL 2>&1' : $cmd . ' > /dev/null 2>&1 &';
        $proses = proc_open($latar, [], $pipa, base_path(), $this->lingkunganBersih());
        if (!is_resource($proses)) {
            return response()->json(['success' => false, 'message' => 'Proses arsip tidak bisa dijalankan dari halaman ini. '
                . 'Jalankan dari PowerShell: ' . $php . ' artisan kanban:archive'], 500);
        }
        proc_close($proses);

        Log::info('Arsip data dijalankan dari halaman Backup', ['user_id' => $user->id, 'php' => $php]);

        return response()->json([
            'success' => true,
            'message' => 'Arsip dijalankan di latar. Status diperbarui otomatis; halaman ini boleh ditutup.',
            'perintah' => $php . ' artisan kanban:archive',
        ]);
    }

    public function unduh(ArsipLog $log)
    {
        if (!Auth::user()?->isAdmin()) {
            abort(403, 'File arsip hanya untuk Super Admin dan Admin.');
        }

        $path = rtrim((string) config('arsip.folder'), '\\/') . DIRECTORY_SEPARATOR . basename((string) $log->file);
        if (!$log->file || !is_file($path)) {
            abort(404, 'File arsip tidak ditemukan di server.');
        }

        return response()->download($path);
    }

    private function ringkas(ArsipLog $l): array
    {
        $db = $l->jumlah['db'] ?? [];

        return [
            'id'       => $l->id,
            'batas'    => $l->batas_tanggal?->format('d-m-Y'),
            'status'   => $l->status === ArsipLog::BERJALAN && !$l->denyut_at?->gte(now()->subMinutes(ArsipLog::DENYUT_MENIT))
                ? 'terhenti' : $l->status,
            'langkah'  => $l->langkah,
            'mulai'    => $l->mulai_at?->format('d-m-Y H:i'),
            'selesai'  => $l->selesai_at?->format('d-m-Y H:i'),
            'kanban'   => ($db['assy_schedule_circuit'] ?? 0) + ($db['assy_schedule_shikake'] ?? 0),
            // Yang benar-benar dihapus; bisa lebih sedikit daripada rencana bila ada yang ditahan
            // karena berubah selama arsip berjalan (ikut arsip berikutnya).
            'jadwal'   => $l->saldo['jadwal_dihapus'] ?? $db['assy_schedule'] ?? 0,
            'listing'  => $l->saldo['listing_dihapus'] ?? $db['listing_stage'] ?? 0,
            'ditahan'  => ($l->saldo['jadwal_ditahan'] ?? 0) + ($l->saldo['listing_ditahan'] ?? 0),
            'pindahan' => $l->saldo['pindahan_baru'] ?? null,
            'file'     => $l->file_ok && $l->file ? route('system.arsip.unduh', $l->id) : null,
            'nama_file' => $l->file,
            'pesan'    => $l->pesan,
        ];
    }

    /**
     * Hanya variabel sistem yang diperlukan Windows dan php (tanpa SystemRoot, proses itu tidak
     * bisa membuka koneksi database); sisanya dibacanya sendiri dari .env. Nama variabel Windows
     * tidak membedakan huruf besar/kecil.
     */
    private function lingkunganBersih(): array
    {
        $perlu = array_flip(['SYSTEMROOT', 'SYSTEMDRIVE', 'WINDIR', 'COMSPEC', 'PATH', 'PATHEXT', 'TEMP', 'TMP', 'USERPROFILE', 'USERNAME',
            'APPDATA', 'LOCALAPPDATA', 'PROGRAMDATA', 'PROGRAMFILES', 'NUMBER_OF_PROCESSORS', 'OS', 'PHPRC', 'HOME', 'LANG']);

        return array_filter(getenv(), fn ($nilai, $nama) => is_string($nilai) && isset($perlu[strtoupper((string) $nama)]), ARRAY_FILTER_USE_BOTH);
    }

    /** php.exe untuk proses latar. Di bawah Apache, PHP_BINARY menunjuk httpd.exe, bukan php. */
    private function php(): string
    {
        $calon = [
            config('arsip.php'),
            (PHP_SAPI === 'cli' || str_contains(strtolower(basename(PHP_BINARY)), 'php')) ? PHP_BINARY : null,
            'C:\\xampp\\php\\php.exe',
        ];
        foreach ($calon as $p) {
            if ($p && is_file($p)) {
                return $p;
            }
        }

        return 'php';
    }
}
