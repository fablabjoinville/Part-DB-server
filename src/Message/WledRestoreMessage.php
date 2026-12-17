<?php

declare(strict_types=1);

namespace App\Message;

final class WledRestoreMessage
{
    /**
     * @param array{start:int, stop:int, startY:int, stopY:int}|null $expect the area this restore belongs to:
     *        segment 1 is only switched off while it still shows it (a newer highlight is left alone).
     *        null, or uninitialized in messages queued by older versions, always switches it off.
     */
    public function __construct(
        public readonly string $host,
        public readonly ?array $expect = null,
    ) {}
}
