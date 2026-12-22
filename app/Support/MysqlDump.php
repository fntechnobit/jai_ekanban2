<?php

namespace App\Support;

/**
 * Lokasi dan opsi koneksi mysqldump, dipakai bersama halaman Backup Database dan arsip.
 */
final class MysqlDump
{
    /** Lokasi mysqldump: config arsip.mysqldump (MYSQLDUMP_PATH), lalu lokasi umum, lalu PATH. */
    public static function find(): ?string
    {
        $configured = config('arsip.mysqldump');
        if ($configured && file_exists($configured)) {
            return $configured;
        }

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
        $which  = PHP_OS_FAMILY === 'Windows' ? 'where mysqldump 2>NUL' : 'which mysqldump 2>/dev/null';
        $result = trim(strtok((string) shell_exec($which), "\r\n") ?: '');

        return $result !== '' && file_exists($result) ? $result : null;
    }

    /** Perintah dasar: executable + koneksi + opsi umum (tanpa nama database). */
    public static function baseCommand(string $executable): string
    {
        $connection = config('database.default');
        $host       = config("database.connections.{$connection}.host", '127.0.0.1');
        $port       = (string) config("database.connections.{$connection}.port", '3306');
        $username   = config("database.connections.{$connection}.username");
        $password   = config("database.connections.{$connection}.password", '');

        $cmd = escapeshellarg($executable)
            . ' --host=' . escapeshellarg($host)
            . ' --port=' . escapeshellarg($port)
            . ' --user=' . escapeshellarg((string) $username)
            . ' --single-transaction'
            . ' --no-tablespaces'
            . ' --default-character-set=utf8mb4';

        if ($password !== '' && $password !== null) {
            $cmd .= ' --password=' . escapeshellarg($password);
        }

        return $cmd;
    }

    public static function database(): string
    {
        return (string) config('database.connections.' . config('database.default') . '.database');
    }
}
