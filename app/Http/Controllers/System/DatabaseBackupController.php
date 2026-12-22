<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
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

        return response()->streamDownload(function () use ($commands, $header) {
            @set_time_limit(0);

            if ($header !== '') {
                echo $header;
            }

            foreach ($commands as $cmd) {
                if (!$this->streamCommand($cmd)) {
                    break;
                }
            }
        }, $filename, [
            'Content-Type'        => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control'       => 'no-store, no-cache, must-revalidate',
            'Pragma'              => 'no-cache',
        ]);
    }

    /**
     * Jalankan satu perintah mysqldump dan teruskan output-nya ke browser.
     * Mengembalikan false bila gagal, agar perintah berikutnya tidak dijalankan.
     */
    private function streamCommand(string $cmd): bool
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes);

        if (!is_resource($process)) {
            echo "\n-- ERROR: Gagal menjalankan mysqldump.\n";
            return false;
        }

        fclose($pipes[0]);

        while (!feof($pipes[1])) {
            echo fread($pipes[1], 8192);
            flush();
        }

        $stderr = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            echo "\n-- MYSQLDUMP ERROR (exit {$exitCode}): " . $stderr . "\n";
            return false;
        }

        return true;
    }

    /**
     * Locate the mysqldump executable.
     * Checks common XAMPP/WAMP/system paths.
     */
    private function findMysqldump(): ?string
    {
        $candidates = [
            'C:\\xampp\\mysql\\bin\\mysqldump.exe',
            'C:\\xampp64\\mysql\\bin\\mysqldump.exe',
            'C:\\wamp64\\bin\\mysql\\mysql8.0.27\\bin\\mysqldump.exe',
            'C:\\wamp\\bin\\mysql\\mysql8.0.27\\bin\\mysqldump.exe',
            '/usr/bin/mysqldump',
            '/usr/local/bin/mysqldump',
            '/opt/homebrew/bin/mysqldump',
            'mysqldump',      // PATH fallback (Unix)
            'mysqldump.exe',  // PATH fallback (Windows)
        ];

        foreach ($candidates as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        // Last resort: check PATH using `where` (Windows) or `which` (Unix)
        $which = PHP_OS_FAMILY === 'Windows' ? 'where mysqldump 2>NUL' : 'which mysqldump 2>/dev/null';
        $result = trim(shell_exec($which) ?? '');

        if ($result && file_exists($result)) {
            return $result;
        }

        return null;
    }
}
