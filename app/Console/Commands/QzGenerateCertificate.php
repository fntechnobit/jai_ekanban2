<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Membuat pasangan kunci privat + sertifikat self-signed untuk QZ Tray.
 *
 * Server memakai kunci privat untuk menandatangani setiap perintah QZ (lihat
 * QzTrayController). Sertifikatnya dipasang sebagai override.crt di folder
 * instalasi QZ Tray tiap PC printer, sehingga QZ mempercayai halaman ini:
 * popup Allow cukup sekali (centang "Remember this decision"), bukan sekali
 * per perintah print seperti mode anonim.
 *
 * Membuat ulang sertifikat = override.crt di SEMUA PC printer harus diganti,
 * karena itu file yang sudah ada tidak ditimpa tanpa --force.
 */
class QzGenerateCertificate extends Command
{
    protected $signature = 'qz:generate-certificate
                            {--days=7300 : Masa berlaku sertifikat (hari)}
                            {--force : Timpa sertifikat yang sudah ada}';

    protected $description = 'Buat sertifikat self-signed + kunci privat untuk penandatanganan QZ Tray';

    public function handle(): int
    {
        $certPath = config('services.qz.certificate');
        $keyPath = config('services.qz.private_key');

        if ((File::exists($certPath) || File::exists($keyPath)) && !$this->option('force')) {
            $this->error('Sertifikat QZ sudah ada:');
            $this->line('  ' . $certPath);
            $this->line('  ' . $keyPath);
            $this->line('Membuat ulang berarti override.crt di SEMUA PC printer harus diganti. Pakai --force bila memang itu maksudnya.');
            return self::FAILURE;
        }

        // openssl di Windows (PHP Laragon) sering tidak menemukan openssl.cnf bawaan,
        // jadi pakai konfigurasi minimal sendiri.
        $cnf = tempnam(sys_get_temp_dir(), 'qzcnf');
        file_put_contents($cnf, implode("\n", [
            '[ req ]',
            'distinguished_name = req_dn',
            '[ req_dn ]',
            '[ v3_qz ]',
            'basicConstraints = critical,CA:TRUE',
            'keyUsage = critical,digitalSignature,keyCertSign',
            'subjectKeyIdentifier = hash',
            '',
        ]));

        try {
            $cfg = [
                'config' => $cnf,
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'digest_alg' => 'sha256',
                'x509_extensions' => 'v3_qz',
            ];

            $key = openssl_pkey_new($cfg);
            if ($key === false) {
                return $this->failWithOpenssl('Gagal membuat kunci privat.');
            }

            $dn = [
                'commonName' => parse_url(config('app.url'), PHP_URL_HOST) ?: 'ekanban',
                'organizationName' => config('app.name', 'E-Kanban'),
                'organizationalUnitName' => 'E-Kanban Print',
            ];
            $csr = openssl_csr_new($dn, $key, $cfg);
            if ($csr === false) {
                return $this->failWithOpenssl('Gagal membuat CSR.');
            }

            $cert = openssl_csr_sign($csr, null, $key, (int) $this->option('days'), $cfg, random_int(1, PHP_INT_MAX));
            if ($cert === false) {
                return $this->failWithOpenssl('Gagal menandatangani sertifikat.');
            }

            openssl_x509_export($cert, $certPem);
            openssl_pkey_export($key, $keyPem, null, $cfg);
        } finally {
            @unlink($cnf);
        }

        File::ensureDirectoryExists(dirname($certPath));
        File::ensureDirectoryExists(dirname($keyPath));
        File::put($certPath, $certPem);
        File::put($keyPath, $keyPem);
        @chmod($keyPath, 0600);

        $this->info('Sertifikat QZ dibuat.');
        $this->line('  Sertifikat : ' . $certPath);
        $this->line('  Kunci      : ' . $keyPath . '  (RAHASIA - jangan disalin ke PC printer)');
        $this->newLine();
        $this->line('Langkah di tiap PC printer:');
        $this->line('  1. Di halaman Print Cutting / Print Shikake klik ikon sertifikat untuk');
        $this->line('     mengunduh pasang-sertifikat-qz-ekanban.bat, lalu jalankan (minta hak admin).');
        $this->line('     Isinya: salin override.crt ke folder QZ Tray + restart QZ Tray.');
        $this->line('  2. Connect ulang dari halaman print, print 1 kanban; di popup Allow');
        $this->line('     centang "Remember this decision", lalu Allow.');
        $this->line('  3. Nyalakan saklar "Per kanban" di halaman print (sekali per PC).');

        return self::SUCCESS;
    }

    private function failWithOpenssl(string $message): int
    {
        $errors = [];
        while ($e = openssl_error_string()) {
            $errors[] = $e;
        }
        $this->error($message);
        foreach (array_slice($errors, -3) as $e) {
            $this->line('  ' . $e);
        }
        return self::FAILURE;
    }
}
