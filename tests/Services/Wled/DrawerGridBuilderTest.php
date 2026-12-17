<?php

declare(strict_types=1);

namespace App\Tests\Services\Wled;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Services\Wled\DrawerGridBuilder;
use App\Services\Wled\WledGeometry;
use App\Settings\MiscSettings\WledSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DrawerGridBuilderTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function builder(?string $rowConfig = null): DrawerGridBuilder
    {
        $settings = (new \ReflectionClass(WledSettings::class))->newInstanceWithoutConstructor();
        if ($rowConfig !== null) {
            $settings->rowConfig = $rowConfig;
        }
        return new DrawerGridBuilder(new WledGeometry($settings), $this->em);
    }

    /** @return array<string, array{name:string, locationId:?int, parts:int}> */
    private function cellsByName(array $grid): array
    {
        $cells = [];
        foreach ($grid as $row) {
            foreach ($row['cells'] as $cell) {
                $cells[$cell['name']] = $cell;
            }
        }
        return $cells;
    }

    public function testBuildCountsPartsPerDrawer(): void
    {
        $category = (new Category())->setName('Cat gaveteira');
        $e05 = (new StorageLocation())->setName('E5');
        $this->em->persist($category);
        $this->em->persist($e05);
        $a = (new Part())->setName('Peça A')->setCategory($category);
        $b = (new Part())->setName('Peça B')->setCategory($category);
        foreach ([$a, $a, $b] as $part) {
            $lot = new PartLot();
            $lot->setStorageLocation($e05);
            $part->addPartLot($lot);
        }
        $this->em->persist($a);
        $this->em->persist($b);
        $this->em->flush();

        $cells = $this->cellsByName($this->builder()->build());

        $this->assertSame(2, $cells['E05']['parts']);
        $this->assertSame($e05->getID(), $cells['E05']['locationId']);
        $this->assertSame(0, $cells['E06']['parts']);
        $this->assertNull($cells['E06']['locationId']);
    }

    public function testRegisteredEmptyDrawerHasLocationAndZeroParts(): void
    {
        $loc = (new StorageLocation())->setName('a12');
        $this->em->persist($loc);
        $this->em->flush();

        $cells = $this->cellsByName($this->builder()->build());
        $this->assertSame($loc->getID(), $cells['A12']['locationId']);
        $this->assertSame(0, $cells['A12']['parts']);
    }

    public function testBuildShapes(): void
    {
        $grid = $this->builder()->build();
        $this->assertSame(['F', 'E', 'D', 'C', 'B', 'A'], array_column($grid, 'letter'));
        $this->assertCount(60, $grid[0]['cells']);
        $this->assertSame('F01', $grid[0]['cells'][0]['name']);
        $this->assertCount(12, $grid[5]['cells']);
        $this->assertSame(5, $grid[5]['perDrawer']);
        $this->assertSame('B30', $grid[4]['cells'][29]['name']);
    }

    public function testBuildWithInvalidRowConfig(): void
    {
        $this->assertSame([], $this->builder('{')->build());
    }
}
