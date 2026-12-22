<?php

namespace Tests\Unit;

use App\Helpers\ImportHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Lot yang tidak terbaca harus menolak barisnya, bukan menjadi kosong lalu dianggap lot 1. */
class ImportHelperLotTest extends TestCase
{
    #[DataProvider('sah')]
    public function test_lot_yang_sah($isi, int $harus): void
    {
        $this->assertSame($harus, ImportHelper::lot($isi));
    }

    public static function sah(): array
    {
        return [[40, 40], ['40', 40], [40.0, 40], [' 40 ', 40], ["\u{00A0}40\u{00A0}", 40], ['1', 1]];
    }

    #[DataProvider('tidakSah')]
    public function test_lot_yang_ditolak($isi): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ImportHelper::lot($isi);
    }

    public static function tidakSah(): array
    {
        return [[null], [''], ['  '], ['40 pcs'], ['40,5'], [40.5], [0], ['-5'], ['abc']];
    }
}
