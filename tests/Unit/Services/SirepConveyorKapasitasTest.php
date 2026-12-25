<?php

namespace Tests\Unit\Services;

use App\Models\MasterConveyor;
use App\Services\SirepConveyorSyncService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Kapasitas SIREP yang kosong atau 0 tidak pernah menimpa data lama. */
class SirepConveyorKapasitasTest extends TestCase
{
    private function bandingkan(?int $normal, ?int $lembur, ?array $sirep, ?string $sinkron = '2026-12-01 00:00:00'): array
    {
        $conveyor = (new MasterConveyor())->setRawAttributes([
            'id' => 1, 'conveyor' => 'C6', 'is_active' => 1,
            'capacity' => $normal, 'overtime_capacity' => $lembur, 'capacity_synced_at' => $sinkron,
        ]);
        $conveyor->setDateFormat('Y-m-d H:i:s');

        return SirepConveyorSyncService::bandingkan($conveyor, $sirep);
    }

    public static function kasus(): array
    {
        $s = fn ($n, $o) => ['name' => 'C6', 'normal_capacity' => $n, 'overtime_capacity' => $o];

        return [
            'keduanya berubah'         => [$s(140, 200), 140, 200, 'berubah'],
            'angka berupa teks'        => [$s('140', '200'), 140, 200, 'berubah'],
            'lembur null'              => [$s(140, null), 140, 180, 'berubah'],
            'lembur 0'                 => [$s(140, 0), 140, 180, 'berubah'],
            'normal 0, lembur berubah' => [$s(0, 200), 128, 200, 'berubah'],
            'keduanya 0'               => [$s(0, 0), 128, 180, 'kosong'],
            'keduanya null'            => [$s(null, null), 128, 180, 'kosong'],
            'negatif atau teks'        => [$s(-5, 'abc'), 128, 180, 'kosong'],
            'tidak ada di SIREP'       => [null, 128, 180, 'hilang'],
            'sama'                     => [$s(128, 180), 128, 180, 'sama'],
        ];
    }

    #[DataProvider('kasus')]
    public function test_nilai_kosong_memakai_data_lama(?array $sirep, int $normal, int $lembur, string $state): void
    {
        $hasil = $this->bandingkan(128, 180, $sirep);

        $this->assertSame([$normal, $lembur, $state], [$hasil['normal_baru'], $hasil['overtime_baru'], $hasil['state']]);
    }

    public function test_kapasitas_tanpa_waktu_sinkron_dikenali_manual(): void
    {
        $sirep = ['name' => 'C6', 'normal_capacity' => 140, 'overtime_capacity' => 200];

        $this->assertTrue($this->bandingkan(128, 180, $sirep, null)['manual']);
        $this->assertFalse($this->bandingkan(128, 180, $sirep)['manual']);
        $this->assertFalse($this->bandingkan(null, null, $sirep, null)['manual']);
    }
}
