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

namespace App\Twig;

use App\Entity\Parameters\AbstractParameter;
use Twig\Attribute\AsTwigFilter;

/**
 * Formatting helpers for the touch kiosk (/quiosque).
 */
final readonly class KioskExtension
{
    private const PREFIXES = [-12 => 'p', -9 => 'n', -6 => 'µ', -3 => 'm', 0 => '', 3 => 'k', 6 => 'M', 9 => 'G', 12 => 'T'];

    /**
     * Formats a parameter the way it is written on the bench: "4,7 kΩ", "100 nF".
     * A plain typical value with a unit gets an SI prefix and up to 3 decimals in the given locale;
     * anything else (ranges, text values) uses the standard Part-DB formatting.
     */
    #[AsTwigFilter("kiosk_parameter")]
    public function formatParameter(AbstractParameter $parameter, ?string $locale = null): string
    {
        $value = $parameter->getValueTypical();
        if (null === $value || '' === $parameter->getUnit()
            || null !== $parameter->getValueMin() || null !== $parameter->getValueMax()) {
            return $parameter->getFormattedValue();
        }

        // Engineering notation (exponent multiple of 3): 100 nF, not 0,1 µF.
        $exponent = 0.0 === $value ? 0 : (int) (3 * floor(floor(log10(abs($value))) / 3));
        $exponent = max(-12, min(12, $exponent));
        $prefix = self::PREFIXES[$exponent];
        $divisor = 10 ** $exponent;

        $formatter = new \NumberFormatter($locale ?? \Locale::getDefault(), \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 3);
        $formatter->setAttribute(\NumberFormatter::GROUPING_USED, 0);

        $text = $formatter->format($value / $divisor).' '.$prefix.$parameter->getUnit();

        if ('' !== $parameter->getValueText()) {
            $text .= ' '.$parameter->getValueText();
        }

        return $text;
    }
}
