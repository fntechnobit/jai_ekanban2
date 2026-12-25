<?php

namespace Tests\Unit\Services;

use App\Models\MasterConveyor;
use App\Services\SirepConveyorSyncService;
use PHPUnit\Framework\TestCase;

/** Conveyor dicocokkan dengan SIREP lewat nama, tidak pernah lewat ID. */
class SirepConveyorCocokTest extends TestCase
{
    private function cv(int $id, string $nama, ?string $sirep = null, int $sirepId = 0, bool $aktif = true): MasterConveyor
    {
        return (new MasterConveyor())->forceFill([
            'id' => $id, 'conveyor' => $nama, 'sirep_conveyor_code' => $sirep, 'sirep_conveyor_id' => $sirepId, 'is_active' => $aktif,
        ]);
    }

    public function test_id_sirep_yang_tertukar_tidak_menukar_conveyor(): void
    {
        $master = [$this->cv(1, 'C1', 'C1', 20), $this->cv(2, 'C4', 'C4', 10)];

        $this->assertSame(1, SirepConveyorSyncService::cocokkan($master, 'C1')->id);
        $this->assertSame(2, SirepConveyorSyncService::cocokkan($master, 'C4')->id);
    }

    public function test_nama_sirep_didahulukan_dari_nama_lokal(): void
    {
        // Lokal "Line A" bernama C1 di SIREP; huruf besar kecil dan spasi tepi diabaikan.
        $master = [$this->cv(1, 'Line A', 'C1')];

        $this->assertSame(1, SirepConveyorSyncService::cocokkan($master, ' c1 ')->id);
        $this->assertNull(SirepConveyorSyncService::cocokkan($master, 'Line A'));
    }

    public function test_nama_lokal_dipakai_bila_nama_sirep_kosong(): void
    {
        $this->assertSame(3, SirepConveyorSyncService::cocokkan([$this->cv(3, 'AB5')], 'AB5')->id);
        $this->assertNull(SirepConveyorSyncService::cocokkan([$this->cv(3, 'AB5')], 'AB50'));
    }

    public function test_conveyor_aktif_didahulukan(): void
    {
        $master = [$this->cv(1, 'C1', null, 0, false), $this->cv(2, 'C1 baru', 'C1')];

        $this->assertSame(2, SirepConveyorSyncService::cocokkan($master, 'C1')->id);
    }
}
