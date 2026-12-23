<?php

namespace Tests\Unit\Helpers;

use App\Helpers\BarcodeHelper;
use Tests\TestCase;

/**
 * QR dan barcode tiket harus dikirim di dalam HTML, tidak pernah disimpan sebagai file.
 * Cache file pernah menumpuk sampai ±1,5 juta PNG dan membuat print melambat.
 */
class BarcodeHelperTest extends TestCase
{
    private string $folderLama;

    private string $folderUji;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folderLama = $this->app->storagePath();
        $this->folderUji = sys_get_temp_dir() . '/uji_barcode_' . uniqid();
        mkdir($this->folderUji . '/app/public', 0755, true);
        $this->app->useStoragePath($this->folderUji);
        config(['filesystems.disks.public.root' => $this->folderUji . '/app/public']);
    }

    protected function tearDown(): void
    {
        $this->app->useStoragePath($this->folderLama);
        (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($this->folderUji);

        parent::tearDown();
    }

    public function test_tiket_circuit_memakai_data_uri_tanpa_menulis_file(): void
    {
        $circuit = (object) ['barcode_kanban' => 'K-UJI-1', 'cct_no' => '1', 'barcode_mesin' => 'B-AK172.A', 'cct_code' => 'X'];

        BarcodeHelper::generateCircuitBarcodes($circuit);

        $this->assertPng($circuit->qr_code_path);
        [$lebar, $tinggi] = $this->assertPng($circuit->barcode_path);
        $this->assertSame($circuit->barcode_width, $lebar, 'lebar cell tiket dihitung dari lebar PNG');
        $this->assertSame(BarcodeHelper::CODE39_HEIGHT, $tinggi);
        $this->assertSame([], (new \Illuminate\Filesystem\Filesystem())->allFiles($this->folderUji));
    }

    public function test_kode_berbeda_tidak_tertukar(): void
    {
        $this->assertNotSame(BarcodeHelper::generateQRCodeInline('A1'), BarcodeHelper::generateQRCodeInline('A2'));
        $this->assertSame(BarcodeHelper::generateQRCodeInline('A1'), BarcodeHelper::generateQRCodeInline('A1'));
        $this->assertNotSame(BarcodeHelper::generateCode39Inline('A1'), BarcodeHelper::generateCode39Inline('A2'));
        $this->assertNotSame(BarcodeHelper::generateCode39Inline('A1', 50), BarcodeHelper::generateCode39Inline('A1', 88));
    }

    public function test_data_kosong_atau_tidak_valid_menghasilkan_null(): void
    {
        $this->assertNull(BarcodeHelper::generateQRCodeInline(''));
        $this->assertNull(BarcodeHelper::generateCode39Inline(null));
        $this->assertNull(BarcodeHelper::generateCode39Inline('A,B'));
    }

    /** @return array{int, int} lebar dan tinggi */
    private function assertPng(?string $dataUri): array
    {
        $this->assertStringStartsWith('data:image/png;base64,', (string) $dataUri);
        $ukuran = getimagesizefromstring(base64_decode(substr($dataUri, 22)));
        $this->assertNotFalse($ukuran);

        return [$ukuran[0], $ukuran[1]];
    }
}
