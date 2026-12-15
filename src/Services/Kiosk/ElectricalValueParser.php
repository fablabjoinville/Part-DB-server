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

namespace App\Services\Kiosk;

/**
 * Parses electrical values typed on the kiosk keyboard: "4k7", "4,7 kΩ", "100n", "22pF".
 */
final class ElectricalValueParser
{
    private const PREFIXES = [
        'p' => 1e-12, 'n' => 1e-9, 'u' => 1e-6, 'µ' => 1e-6, 'μ' => 1e-6,
        'm' => 1e-3, 'k' => 1e3, 'K' => 1e3, 'M' => 1e6, 'G' => 1e9,
    ];

    private const REGEX = '/^(\d+(?:\.\d+)?)\s*([pnuµμmkKMG])?(\d+)?\s*((?i:Ω|ohms?|F|H))?$/u';

    public function parse(string $input): ?ParsedValue
    {
        $input = str_replace(',', '.', trim($input));
        if ($input === '' || preg_match(self::REGEX, $input, $m) !== 1) {
            return null;
        }

        $number = $m[1];
        $prefix = $m[2] ?? '';
        $decimals = $m[3] ?? '';
        $unitRaw = $m[4] ?? '';

        if ($decimals !== '') {
            // Bench form (4k7): trailing digits only valid after a prefix and an integer part.
            if ($prefix === '' || str_contains($number, '.')) {
                return null;
            }
            $number .= '.' . $decimals;
        }

        $value = (float) $number * ($prefix === '' ? 1.0 : self::PREFIXES[$prefix]);

        $unit = null;
        if ($unitRaw !== '') {
            $upper = mb_strtoupper($unitRaw);
            $unit = match (true) {
                $upper === 'F' => 'F',
                $upper === 'H' => 'H',
                default => 'Ω',
            };
        }

        if (!is_finite($value)) {
            return null;
        }

        return new ParsedValue($value, $unit);
    }
}
