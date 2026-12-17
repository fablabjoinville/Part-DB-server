<?php

declare(strict_types=1);

namespace App\Services\Wled;

/**
 * A rectangle of the WLED 2D matrix (stop coordinates are exclusive), plus the
 * per-row host override from the row configuration (null = use the default host).
 */
final readonly class WledArea
{
    public function __construct(
        public int $startX,
        public int $stopX,
        public int $startY,
        public int $stopY,
        public ?string $host,
    ) {
    }
}
