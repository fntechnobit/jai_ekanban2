<?php

namespace Tests\Feature;

use App\Support\PrintBerjalan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Penanda "sedang dicetak": menahan unverify dan batal generate, dan memperingatkan layar lain. */
class PrintBerjalanTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_23_000002_create_cetak_berjalan_table.php'))->up();
    }

    private function grup(): array
    {
        return DB::table('cetak_berjalan')->orderBy('grup')->pluck('grup')->all();
    }

    public function test_jadwal_yang_sedang_dicetak_terdeteksi_lalu_kedaluwarsa(): void
    {
        $this->assertNull(PrintBerjalan::sejak([10, 11]));

        $this->assertNull(PrintBerjalan::mulai('circuit', ['12-77', '10-501', '10-502', 'rusak'], 'A'));

        $this->assertNotNull(PrintBerjalan::sejak([10, 11]));
        $this->assertNotNull(PrintBerjalan::sejak([12], true));
        $this->assertNull(PrintBerjalan::sejak([11, 13]));
        $this->assertNull(PrintBerjalan::sejak([]));
        $this->assertSame(['circuit-10-501', 'circuit-10-502', 'circuit-12-77'], $this->grup());

        $this->travel(PrintBerjalan::MENIT + 1)->minutes();
        $this->assertNull(PrintBerjalan::sejak([10, 12]));
    }

    public function test_layar_lain_diperingatkan_dan_bisa_mengambil_alih(): void
    {
        PrintBerjalan::mulai('circuit', ['1-1', '1-2'], 'A');

        // Sebagian saja yang sama: ditolak utuh, dan yang tidak bentrok tidak ikut ditandai.
        $this->assertSame(1, PrintBerjalan::mulai('circuit', ['1-2', '1-3'], 'B')['jumlah']);
        $this->assertSame(['circuit-1-1', 'circuit-1-2'], $this->grup());

        // Layar yang sama boleh mengulang; shikake dengan nomor yang sama bukan kanban yang sama.
        $this->assertNull(PrintBerjalan::mulai('circuit', ['1-1', '1-2'], 'A'));
        $this->assertNull(PrintBerjalan::mulai('shikake', ['1-2'], 'B'));

        // Operator memilih "Tetap cetak": giliran layar A yang diperingatkan.
        $this->assertNull(PrintBerjalan::mulai('circuit', ['1-2', '1-3'], 'B', true));
        $this->assertSame(1, PrintBerjalan::mulai('circuit', ['1-1', '1-2'], 'A')['jumlah']);
    }

    public function test_izin_dilepas_sesudah_selesai_batal_atau_kedaluwarsa(): void
    {
        PrintBerjalan::mulai('circuit', ['1-1', '1-2'], 'A');

        PrintBerjalan::lepas('circuit', ['1-1', '1-2'], 'B');   // bukan miliknya
        $this->assertCount(2, $this->grup());

        PrintBerjalan::lepas('circuit', ['1-1'], 'A');          // batal sebelum dikirim
        $this->assertNull(PrintBerjalan::mulai('circuit', ['1-1'], 'B'));

        PrintBerjalan::lepas('circuit', ['1-1', '1-2']);        // status printed tersimpan
        $this->assertSame([], $this->grup());
        $this->assertNull(PrintBerjalan::sejak([1]));

        PrintBerjalan::mulai('circuit', ['1-1'], 'A');
        $this->travel(PrintBerjalan::MENIT + 1)->minutes();
        $this->assertNull(PrintBerjalan::mulai('circuit', ['1-1'], 'B'));
    }

    public function test_penanda_lama_dibuang_sendiri(): void
    {
        PrintBerjalan::mulai('circuit', ['1-1', '2-1'], 'A');
        $this->travel(2)->days();

        for ($i = 0; $i < 1000 && count($this->grup()) !== 1; $i++) {
            PrintBerjalan::mulai('circuit', ['3-1'], 'A');
        }

        $this->assertSame(['circuit-3-1'], $this->grup());
    }

    public function test_gangguan_penanda_tidak_menghentikan_print(): void
    {
        Schema::drop('cetak_berjalan');

        $this->assertNull(PrintBerjalan::mulai('circuit', ['10-501'], 'A'));
        PrintBerjalan::lepas('circuit', ['10-501']);
    }
}
