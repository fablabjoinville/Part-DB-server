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

use App\Services\Kiosk\ElectricalValueParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ElectricalValueParserTest extends TestCase
{
    public static function parseProvider(): \Generator
    {
        $cases = [
            ['4k7', 4700.0, null], ['4,7k', 4700.0, null], ['4.7k', 4700.0, null],
            ['4700', 4700.0, null], ['4,7 kΩ', 4700.0, 'Ω'], ['4k7 ohm', 4700.0, 'Ω'],
            ['5M6', 5.6e6, null], ['150M', 150e6, null], ['100n', 1e-7, null],
            ['4n7', 4.7e-9, null], ['10µ', 1e-5, null], ['10u', 1e-5, null],
            ['22pF', 2.2e-11, 'F'], ['10 Ω', 10.0, 'Ω'], ['1m', 1e-3, null],
        ];
        foreach ($cases as $c) {
            yield $c[0] => $c;
        }
    }

    #[DataProvider('parseProvider')]
    public function testParse(string $in, ?float $value, ?string $unit): void
    {
        $r = (new ElectricalValueParser())->parse($in);
        $this->assertNotNull($r);
        $this->assertEqualsWithDelta($value, $r->value, abs($value) * 1e-9);
        $this->assertSame($unit, $r->unit);
    }

    public static function invalidProvider(): \Generator
    {
        foreach (['resistor', '', '   ', 'k', '4k7k', 'abc4k7', '47 5', '4.7k5'] as $i) {
            yield $i === '' ? 'empty' : $i => [$i];
        }
    }

    public function testParseHugeNumberIsNull(): void
    {
        $this->assertNull((new ElectricalValueParser())->parse(str_repeat('9', 400)));
    }

    #[DataProvider('invalidProvider')]
    public function testParseInvalid(string $in): void
    {
        $this->assertNull((new ElectricalValueParser())->parse($in));
    }
}
