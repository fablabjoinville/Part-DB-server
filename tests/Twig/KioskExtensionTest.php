<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Entity\Parameters\PartParameter;
use App\Twig\KioskExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KioskExtensionTest extends TestCase
{
    public static function values(): iterable
    {
        yield 'kilo ohm' => [4700.0, 'Ω', 'pt_BR', '4,7 kΩ'];
        yield 'mega ohm' => [150e6, 'Ω', 'pt_BR', '150 MΩ'];
        yield 'nano farad' => [100e-9, 'F', 'pt_BR', '100 nF'];
        yield 'ohm' => [10.0, 'Ω', 'pt_BR', '10 Ω'];
        yield 'english' => [4700.0, 'Ω', 'en', '4.7 kΩ'];
    }

    #[DataProvider('values')]
    public function testFormatsTypicalValueWithSiPrefix(float $value, string $unit, string $locale, string $expected): void
    {
        $param = (new PartParameter())->setName('X')->setValueTypical($value)->setUnit($unit);

        $this->assertSame($expected, (new KioskExtension())->formatParameter($param, $locale));
    }

    public function testFallsBackToTheStandardFormatting(): void
    {
        $param = (new PartParameter())->setName('Potência')->setValueText('1/4 W');

        $this->assertSame($param->getFormattedValue(), (new KioskExtension())->formatParameter($param, 'pt_BR'));
    }
}
