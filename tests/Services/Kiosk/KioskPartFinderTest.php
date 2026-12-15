<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Tests\Services\Kiosk;

use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Services\Kiosk\ElectricalValueParser;
use App\Services\Kiosk\KioskPartFinder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class KioskPartFinderTest extends KernelTestCase
{
    private KioskPartFinder $finder;
    private EntityManagerInterface $em;
    private Category $passivos;
    private Category $resistores;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->finder = new KioskPartFinder($this->em, new ElectricalValueParser());

        $this->passivos = (new Category())->setName('Passivos');
        $this->resistores = (new Category())->setName('Resistores');
        $this->resistores->setParent($this->passivos);
        $this->em->persist($this->passivos);
        $this->em->persist($this->resistores);

        // Created out of order on purpose: ordering must come from the value
        foreach ([['Res 47k', 47000.0], ['Res 4k7', 4700.0], ['Res 10R', 10.0]] as [$name, $value]) {
            $part = (new Part())->setName($name)->setCategory($this->resistores);
            $part->setDescription('Resistor de filme');
            $part->setTags('smd,metal');
            $this->addParam($part, 'Resistência', $value, 'Ω');
            $this->addParam($part, 'Tolerância', 5.0, '%');
            $this->em->persist($part);
        }
        $this->em->flush();
    }

    private function addParam(Part $part, string $name, float $value, string $unit): void
    {
        $p = new PartParameter();
        $p->setName($name);
        $p->setValueTypical($value);
        $p->setUnit($unit);
        $part->addParameter($p);
    }

    /** @return list<string> */
    private function names(array $parts): array
    {
        return array_map(static fn (Part $p) => $p->getName(), $parts);
    }

    public function testSearchByBenchValue(): void
    {
        $this->assertSame(['Res 4k7'], $this->names($this->finder->search('4k7')));
    }

    public function testSearchIgnoresPercentParams(): void
    {
        $this->assertSame([], $this->finder->search('5'));
    }

    public function testSearchByText(): void
    {
        $this->assertSame(['Res 10R', 'Res 4k7', 'Res 47k'], $this->names($this->finder->search('RESISTOR')));
        $this->assertCount(3, $this->finder->search('smd'));
        $this->assertCount(3, $this->finder->search('Res'));
    }

    public function testTopCategoriesRecursive(): void
    {
        $top = $this->finder->topCategories();
        $found = array_values(array_filter($top, fn (array $r) => $r['category']->getName() === 'Passivos'));
        $this->assertCount(1, $found);
        $this->assertSame(3, $found[0]['count']);
        foreach ($top as $row) {
            $this->assertGreaterThan(0, $row['count']);
            $this->assertNull($row['category']->getParent());
        }
    }

    public function testPartsInCategorySortedByValue(): void
    {
        $this->assertSame(['Res 10R', 'Res 4k7', 'Res 47k'], $this->names($this->finder->partsInCategory($this->passivos)));
    }

    public function testSearchHandlesEmptyAndHugeInput(): void
    {
        $this->assertSame([], $this->finder->search(''));
        $this->assertSame([], $this->finder->search('   '));
        $this->assertSame([], $this->finder->search(str_repeat('x', 500)));
        $this->assertSame([], $this->finder->search(str_repeat('9', 500)));
    }

    public function testSearchEscapesLikeWildcards(): void
    {
        $this->assertSame([], $this->finder->search('%'));
    }

    public function testUnitRestrictedValueOnlyMatchesThatUnit(): void
    {
        $this->assertSame([], $this->finder->search('4k7F'));
        $this->assertSame([], $this->finder->search('4k7H'));
        $this->assertSame(['Res 4k7'], $this->names($this->finder->search('4k7Ω')));
    }

    public function testPartsInCategoryIsCapped(): void
    {
        $category = (new Category())->setName('Muitas peças');
        $this->em->persist($category);
        for ($i = 0; $i <= KioskPartFinder::CATEGORY_LIMIT; $i++) {
            $this->em->persist((new Part())->setName(sprintf('Peça %03d', $i))->setCategory($category));
        }
        $this->em->flush();

        $parts = $this->finder->partsInCategory($category);

        $this->assertCount(KioskPartFinder::CATEGORY_LIMIT, $parts);
        $this->assertSame('Peça 000', $parts[0]->getName());
    }

    public function testSortUsesFirstElectricalParameterAndKeepsPartsWithoutValueLast(): void
    {
        $part = (new Part())->setName('AAA sem valor')->setCategory($this->resistores);
        $part->setDescription('Resistor de filme');
        $this->em->persist($part);
        $this->em->flush();

        $this->assertSame(['Res 10R', 'Res 4k7', 'Res 47k', 'AAA sem valor'], $this->names($this->finder->search('Resistor')));
        $this->assertSame(['Res 10R'], $this->names($this->finder->search('Resistor', 1)));
    }
}
