<?php

declare(strict_types=1);

namespace App\Tests\Services\Wled;

use App\Entity\Parts\StorageLocation;
use App\Services\Wled\WledArea;
use App\Services\Wled\WledGeometry;
use App\Settings\MiscSettings\WledSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WledGeometryTest extends TestCase
{
    private function geometry(?string $rowConfig = null): WledGeometry
    {
        $settings = (new \ReflectionClass(WledSettings::class))->newInstanceWithoutConstructor();
        if ($rowConfig !== null) {
            $settings->rowConfig = $rowConfig;
        }
        return new WledGeometry($settings);
    }

    public function testRowsOrderedByY(): void
    {
        $rows = $this->geometry()->rows();
        $this->assertSame(['F', 'E', 'D', 'C', 'B', 'A'], array_keys($rows));
        $this->assertSame(12, $rows['A']['drawers']);
        $this->assertSame(30, $rows['B']['drawers']);
        $this->assertSame(60, $rows['F']['drawers']);
        $this->assertSame(['y' => 5, 'perDrawer' => 5, 'drawers' => 12, 'host' => null], $rows['A']);
    }

    public function testCell(): void
    {
        $g = $this->geometry();
        $this->assertEquals(new WledArea(34, 35, 1, 2, null), $g->cell('E35'));
        $this->assertEquals(new WledArea(10, 15, 5, 6, null), $g->cell('a3'));
        $this->assertEquals(new WledArea(58, 60, 4, 5, null), $g->cell('B30'));
    }

    #[DataProvider('outOfRange')]
    public function testCellOutOfRange(string $name): void
    {
        $this->assertNull($this->geometry()->cell($name));
    }

    public static function outOfRange(): iterable
    {
        foreach (['Z9', 'E0', 'E61', 'A13', 'B31', 'E 35', '', 'xx', 'E35x'] as $n) {
            yield $n => [$n];
        }
    }

    public function testRow(): void
    {
        $g = $this->geometry();
        $this->assertEquals(new WledArea(0, 60, 5, 6, null), $g->row('A'));
        $this->assertEquals(new WledArea(0, 60, 0, 1, null), $g->row('f'));
        $this->assertNull($g->row('z'));
        $this->assertNull($g->row('AB'));
    }

    public function testRowHostOverride(): void
    {
        $g = $this->geometry('{"G":{"y":0,"perDrawer":1,"host":"10.0.0.9"}}');
        $this->assertSame('10.0.0.9', $g->cell('G1')?->host);
        $this->assertSame('10.0.0.9', $g->row('G')?->host);
    }

    public function testInvalidRowConfigGivesNoRows(): void
    {
        foreach (['{', '', '[]', '"x"'] as $cfg) {
            $g = $this->geometry($cfg);
            $this->assertSame([], $g->rows(), $cfg);
            $this->assertNull($g->cell('E1'), $cfg);
        }
    }

    public function testForLocationManualOverrideWins(): void
    {
        $loc = (new StorageLocation())->setName('E35');
        $loc->setWledLedStart(3)->setWledLedEnd(5);
        $this->assertEquals(new WledArea(3, 6, 0, 1, null), $this->geometry()->forLocation($loc));
    }

    public function testForLocationManualOverrideClampedToMatrixWidth(): void
    {
        $loc = (new StorageLocation())->setName('Fita');
        $loc->setWledLedStart(50)->setWledLedEnd(99);
        $this->assertEquals(new WledArea(50, 60, 0, 1, null), $this->geometry()->forLocation($loc));
    }

    public function testForLocationByName(): void
    {
        $loc = (new StorageLocation())->setName(' E35 ');
        $this->assertEquals(new WledArea(34, 35, 1, 2, null), $this->geometry()->forLocation($loc));
        $this->assertNull($this->geometry()->forLocation((new StorageLocation())->setName('Prateleira')));
    }
}
