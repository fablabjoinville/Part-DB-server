<?php

declare(strict_types=1);

namespace App\Services\Wled;

use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Builds the drawer grid of the "Gaveteira" page: one row per configured LED row,
 * one cell per drawer, with the storage location of that drawer (if registered) and its number of parts.
 */
final class DrawerGridBuilder
{
    public function __construct(
        private readonly WledGeometry $geometry,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<array{letter:string, perDrawer:int, cells: list<array{name:string, locationId:?int, parts:int}>}>
     */
    public function build(): array
    {
        $rows = $this->geometry->rows();
        if ($rows === []) {
            return [];
        }

        $locations = $this->locationsByDrawer();
        $grid = [];
        foreach ($rows as $letter => $row) {
            $cells = [];
            for ($i = 1; $i <= $row['drawers']; $i++) {
                $key = $letter.$i;
                $cells[] = [
                    'name' => $letter.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                    'locationId' => $locations[$key]['id'] ?? null,
                    'parts' => $locations[$key]['parts'] ?? 0,
                ];
            }
            $grid[] = ['letter' => $letter, 'perDrawer' => $row['perDrawer'], 'cells' => $cells];
        }

        return $grid;
    }

    /**
     * Storage locations named like a drawer ("E5", "e05"), keyed by normalized name ("E5").
     * When two locations share a drawer name, the first one wins and the parts are summed.
     *
     * @return array<string, array{id:int, parts:int}>
     */
    private function locationsByDrawer(): array
    {
        $result = $this->em->createQueryBuilder()
            ->select('s.id AS id', 's.name AS name', 'COUNT(DISTINCT IDENTITY(pl.part)) AS parts')
            ->from(StorageLocation::class, 's')
            ->leftJoin(PartLot::class, 'pl', 'WITH', 'pl.storage_location = s')
            ->groupBy('s.id', 's.name')
            ->orderBy('s.id')
            ->getQuery()
            ->getArrayResult();

        $byDrawer = [];
        foreach ($result as $row) {
            if (!preg_match('/^([A-Za-z])0*(\d+)$/', trim((string) $row['name']), $m)) {
                continue;
            }
            $key = strtoupper($m[1]).$m[2];
            if (isset($byDrawer[$key])) {
                $byDrawer[$key]['parts'] += (int) $row['parts'];
            } else {
                $byDrawer[$key] = ['id' => (int) $row['id'], 'parts' => (int) $row['parts']];
            }
        }

        return $byDrawer;
    }
}
