<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Support\MysqlDump;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DatabaseBackupController extends Controller
{
    /** Default jumlah hari ke belakang untuk backup per rentang tanggal. */
    private const DEFAULT_RANGE_DAYS = 7;

    /**
     * Tabel transaksi yang datanya difilter per rentang tanggal => kolom tanggalnya.
     * Tabel lain (master, balance, user, menu, dll) selalu ikut utuh supaya
     * hasil restore tetap bisa dipakai.
     *
     * assy_schedule_circuit/shikake memakai release_date, yang nilainya selalu
     * sama dengan assy_schedule.schedule induknya.
     */
    private const DATE_FILTERED_TABLES = [
        'assy_schedule'         => 'schedule',
        'assy_schedule_circuit' => 'release_date',
        'assy_schedule_shikake' => 'release_date',
        'listing_stage'         => 'listing_date_time',
        'kanban_generation_log' => 'schedule_date',
        'kanban_generation'     => 'schedule_date',
        'generate_draft'        => 'schedule_date',
        'addition_log_circuit'  => 'addition_date',
        'addition_log_shikake'  => 'addition_date',
        'defect_log_circuit'    => 'defect_date',
        'defect_log_shikake'    => 'defect_date',
    ];

    /**
     * Display the database backup page.
     */
    public function index()
    {
        $connection = config('database.default');
        $host       = config("database.connections.{$connection}.host", '127.0.0.1');
        $database   = config("database.connections.{$connection}.database");
        $username   = config("database.connections.{$connection}.username");

        $tableCount     = 0;
        $dbSizeMb       = 0;
        $filteredTables = [];

        try {
            $tables = DB::select('SHOW TABLES');
            $tableCount = count($tables);

            $sizes = DB::select("
                SELECT table_name AS name,
                       ROUND((data_length + index_length) / 1024 / 1024, 2) AS size_mb
                FROM information_schema.tables
                WHERE table_schema = ? AND table_type = 'BASE TABLE'
            ", [$database]);

            $sizeByTable = [];
            foreach ($sizes as $row) {
                $sizeByTable[$row->name] = (float) $row->size_mb;
            }

            $dbSizeMb = round(array_sum($sizeByTable), 2);

            foreach (self::DATE_FILTERED_TABLES as $table => $column) {
                if (array_key_exists($table, $sizeByTable)) {
                    $filteredTables[] = [
                        'table'   => $table,
                        'column'  => $column,
                        'size_mb' => $sizeByTable[$table],
                    ];
                }
            }
        } catch (\Exception $e) {
            // non-blocking; will show 0 on error
        }

        $defaultFrom = now()->subDays(self::DEFAULT_RANGE_DAYS)->toDateString();
        $defaultDays = self::DEFAULT_RANGE_DAYS;

        return view('system.database_backup.index', compact(
            'host', 'database', 'username', 'tableCount', 'dbSizeMb', 'connection',
            'filteredTables', 'defaultFrom', 'defaultDays'
        ));
    }

    /**
     * Stream a mysqldump .sql file to the browser for download.
     *
     * mode=full  : seluruh database (perilaku lama).
     * mode=range : struktur semua tabel + data master utuh, sedangkan data
     *              tabel transaksi hanya dalam rentang tanggal date_from..date_to
     *              (date_to kosong = sampai data terbaru, termasuk jadwal ke depan).
     */
    public function download(Request $request)
    {
        $validated = $request->validate([
            'mode'      => 'nullable|in:full,range',
            'date_from' => 'required_if:mode,range|nullable|date_format:Y-m-d',
            'date_to'   => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
        ], [
            'date_from.required_if'  => 'Tanggal awal wajib diisi untuk backup per rentang tanggal.',
            'date_to.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal awal.',
        ]);

        $mode = $validated['mode'] ?? 'full';

        $connection = config('database.default');

        if ($connection !== 'mysql') {
            return back()->withErrors(['error' => 'Database backup hanya mendukung koneksi MySQL.']);
        }

        $host     = config("database.connections.{$connection}.host", '127.0.0.1');
        $port     = (string) config("database.connections.{$connection}.port", '3306');
        $database = config("database.connections.{$connection}.database");
        $username = config("database.connections.{$connection}.username");
        $password = config("database.connections.{$connection}.password", '');

        $mysqldump = $this->findMysqldump();

        if (!$mysqldump) {
            return back()->withErrors(['error' => 'Executable mysqldump tidak ditemukan. Pastikan MySQL client tools sudah terinstall.']);
        }

        // Opsi koneksi + opsi umum yang dipakai semua pemanggilan mysqldump
        $base = escapeshellarg($mysqldump)
            . ' --host='    . escapeshellarg($host)
            . ' --port='    . escapeshellarg($port)
            . ' --user='    . escapeshellarg($username)
            . ' --single-transaction'
            . ' --no-tablespaces'
            . ' --default-character-set=utf8mb4';

        if ($password !== '' && $password !== null) {
            $base .= ' --password=' . escapeshellarg($password);
        }

        $db = escapeshellarg($database);

        if ($mode === 'full') {
            $filename = 'backup_' . now()->format('Y_m_d_His') . '.sql';
            $commands = [
                $base . ' --routines --triggers --add-drop-table ' . $db,
            ];
            $header = '';
        } else {
            $from = Carbon::createFromFormat('Y-m-d', $validated['date_from'])->startOfDay();
            $to   = !empty($validated['date_to'])
                ? Carbon::createFromFormat('Y-m-d', $validated['date_to'])->startOfDay()
                : null;

            // Hanya tabel yang benar-benar ada (base table) yang ikut difilter
            $existing = collect(DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"))
                ->map(fn ($row) => array_values((array) $row)[0])
                ->all();
            $filtered = array_intersect_key(self::DATE_FILTERED_TABLES, array_flip($existing));

            $filename = 'backup_' . now()->format('Y_m_d_His')
                . '_parsial_' . $from->format('Ymd') . '-' . ($to ? $to->format('Ymd') : 'terbaru')
                . '.sql';

            $ignore = '';
            foreach (array_keys($filtered) as $table) {
                $ignore .= ' --ignore-table=' . escapeshellarg($database . '.' . $table);
            }

            $commands = [
                // 1. Struktur semua tabel + routine + trigger (tanpa data)
                $base . ' --no-data --routines --triggers --add-drop-table ' . $db,
                // 2. Data utuh untuk tabel di luar daftar filter (master, balance, dll)
                $base . ' --no-create-info --skip-triggers' . $ignore . ' ' . $db,
            ];

            // 3. Data tabel transaksi, hanya dalam rentang tanggal
            foreach ($filtered as $table => $column) {
                $where = "`{$column}` >= '" . $from->toDateString() . "'";
                if ($to) {
                    // batas atas eksklusif hari berikutnya agar kolom datetime ikut tercakup
                    $where .= " AND `{$column}` < '" . $to->copy()->addDay()->toDateString() . "'";
                }

                $commands[] = $base . ' --no-create-info --skip-triggers'
                    . ' --where=' . escapeshellarg($where)
                    . ' ' . $db . ' ' . escapeshellarg($table);
            }

            $header = "-- Backup PARSIAL database {$database}\n"
                . '-- Data transaksi (' . implode(', ', array_keys($filtered)) . ")\n"
                . '-- hanya tanggal ' . $from->toDateString() . ' s/d '
                . ($to ? $to->toDateString() : 'data terbaru') . ".\n"
                . "-- Tabel lainnya (master, balance, user, menu, dll) disertakan utuh.\n\n";
        }

        // Semua dump dibuat dan diperiksa DULU, baru dikirim. Kalau mysqldump gagal, halaman
        // menampilkan pesannya; dulu browser tetap menerima file .sql kecil berisi teks error
        // yang terlihat seperti backup berhasil.
        @set_time_limit(0);
        try {
            $berkas = $this->buatDump($commands);
        } catch (\RuntimeException $e) {
            report($e);

            return back()->withErrors(['error' => 'Backup gagal, tidak ada file yang diunduh. ' . $e->getMessage()]);
        }

        $respons = response()->streamDownload(function () use ($berkas, $header) {
            @set_time_limit(0);
            echo $header;
            foreach ($berkas as $file) {
                $in = fopen($file, 'rb');
                while ($in && !feof($in)) {
                    echo fread($in, 1048576);
                    flush();
                }
                if ($in) {
                    fclose($in);
                }
                @unlink($file);
            }
        }, $filename, [
            'Content-Type'        => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            // Dengan ukuran ini browser tahu bila unduhan terputus di tengah jalan.
            'Content-Length'      => (string) (strlen($header) + array_sum(array_map('filesize', $berkas))),
            'Cache-Control'       => 'no-store, no-cache, must-revalidate',
            'Pragma'              => 'no-cache',
        ]);

        // Halaman menunggu cookie ini untuk tahu unduhannya sudah mulai.
        if (preg_match('/^[a-z0-9]{6,20}$/', $tanda = (string) $request->input('tanda', ''))) {
            $respons->headers->setCookie(cookie('backup_' . $tanda, '1', 5, null, null, null, false));
        }

        return $respons;
    }

    /**
     * Jalankan mysqldump ke file sementara, satu file per perintah.
     *
     * mysqldump menulis ke file (--result-file) lalu file itu dialirkan. Membaca output mysqldump
     * langsung lewat pipe proc_open sangat lambat di PHP Windows (diukur 22-12-2026: 213 MB lebih
     * dari 7 menit lewat pipe, ±5 detik lewat file).
     *
     * @param  array<int, string>  $commands
     * @return array<int, string>  file berurutan; penerima wajib menghapusnya
     *
     * @throws \RuntimeException
     */
    private function buatDump(array $commands): array
    {
        $folder = storage_path('app/backup-tmp');
        if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
            throw new \RuntimeException("Folder sementara tidak bisa dibuat: {$folder}");
        }

        // Sisa unduhan yang mati di tengah jalan (Apache dimatikan): isinya seluruh database.
        foreach (glob($folder . DIRECTORY_SEPARATOR . 'dump_*.sql') ?: [] as $lama) {
            if (@filemtime($lama) < time() - 6 * 3600) {
                @unlink($lama);
            }
        }

        $berkas = [];
        // File sementara selalu dihapus, juga bila browser memutus unduhan di tengah jalan.
        register_shutdown_function(function () use (&$berkas) {
            foreach ($berkas as $f) {
                @unlink($f);
            }
        });

        foreach ($commands as $cmd) {
            $berkas[] = $file = $folder . DIRECTORY_SEPARATOR . 'dump_' . str_replace('.', '', uniqid('', true)) . '.sql';

            $process = proc_open($cmd . ' --result-file=' . escapeshellarg($file),
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) {
                throw new \RuntimeException('mysqldump tidak bisa dijalankan.');
            }
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            $stderr = trim((string) stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);

            if (($kode = proc_close($process)) !== 0 || !is_file($file)) {
                throw new \RuntimeException("mysqldump gagal (exit {$kode}): " . mb_substr($stderr, 0, 300));
            }
        }

        return $berkas;
    }

    /**
     * Locate the mysqldump executable.
     * Checks common XAMPP/WAMP/system paths.
     */
    private function findMysqldump(): ?string
    {
        return MysqlDump::find();
    }
}
