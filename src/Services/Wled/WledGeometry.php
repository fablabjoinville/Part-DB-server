<?php

declare(strict_types=1);

namespace App\Services\Wled;

use App\Entity\Parts\StorageLocation;
use App\Settings\MiscSettings\WledSettings;

/**
 * Maps drawers ("E35"), whole rows ("E") and storage locations to areas of the WLED matrix,
 * using the row configuration of the WLED settings.
 */
final class WledGeometry
{
    public const MATRIX_WIDTH = 60;

    public function __construct(private readonly WledSettings $settings)
    {
    }

    /**
     * @return array<string, array{y:int, perDrawer:int, drawers:int, host:?string}> ordered by y (top row first)
     */
    public function rows(): array
    {
        $config = json_decode($this->settings->rowConfig, true);
        if (!is_array($config)) {
            return [];
        }

        $rows = [];
        foreach ($config as $letter => $cfg) {
            if (!is_string($letter) || !preg_match('/^[A-Za-z]$/', $letter) || !is_array($cfg) || !isset($cfg['y'])) {
                continue;
            }
            $perDrawer = max(1, (int) ($cfg['perDrawer'] ?? 1));
            $host = $cfg['host'] ?? null;
            $rows[strtoupper($letter)] = [
                'y' => (int) $cfg['y'],
                'perDrawer' => $perDrawer,
                'drawers' => intdiv(self::MATRIX_WIDTH, $perDrawer),
                'host' => is_string($host) && $host !== '' ? $host : null,
            ];
        }
        uasort($rows, static fn (array $a, array $b): int => $a['y'] <=> $b['y']);

        return $rows;
    }

    public function cell(string $name): ?WledArea
    {
        if (!preg_match('/^([A-Za-z])(\d+)$/', $name, $m)) {
            return null;
        }
        $row = $this->rows()[strtoupper($m[1])] ?? null;
        $column = (int) $m[2];
        if ($row === null || $column < 1 || $column > $row['drawers']) {
            return null;
        }
        $startX = ($column - 1) * $row['perDrawer'];

        return new WledArea($startX, $startX + $row['perDrawer'], $row['y'], $row['y'] + 1, $row['host']);
    }

    public function row(string $letter): ?WledArea
    {
        if (!preg_match('/^[A-Za-z]$/', $letter)) {
            return null;
        }
        $row = $this->rows()[strtoupper($letter)] ?? null;
        if ($row === null) {
            return null;
        }

        return new WledArea(0, $row['drawers'] * $row['perDrawer'], $row['y'], $row['y'] + 1, $row['host']);
    }

    /**
     * Manual LED override of the location first, then its name ("E35").
     */
    public function forLocation(StorageLocation $location): ?WledArea
    {
        $start = $location->getWledLedStart();
        $end = $location->getWledLedEnd();
        if ($start !== null && $end !== null && $end >= $start) {
            // WLED clamps segments to the matrix width; clamp here too, so the restore recognizes the segment
            return new WledArea($start, min($end + 1, self::MATRIX_WIDTH), 0, 1, null);
        }

        return $this->cell(trim($location->getName() ?? ''));
    }
}
