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

use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Repository\CategoryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Read-only part lookups for the kiosk: category browsing, text search and bench-value search.
 */
final class KioskPartFinder
{
    /** Units that make a parameter searchable by bench value. */
    private const ELECTRICAL_UNITS = ['Ω', 'F', 'H'];

    private const RELATIVE_TOLERANCE = 1e-6;

    /** Longer queries are never a real search: answer with no results instead of building a huge query. */
    private const MAX_QUERY_LENGTH = 100;

    /** A category page never lists more parts than this (the kiosk is a touch screen, not a data table). */
    public const CATEGORY_LIMIT = 200;

    /** Keeps the IN (...) lists of the sort query well below the bound parameter limits of the databases. */
    private const ID_CHUNK_SIZE = 500;

    public function __construct(private readonly EntityManagerInterface $em, private readonly ElectricalValueParser $parser)
    {
    }

    /**
     * @return list<array{category: Category, count: int}>
     */
    public function topCategories(): array
    {
        /** @var CategoryRepository $repo */
        $repo = $this->em->getRepository(Category::class);

        $result = [];
        foreach ($repo->findNodesForParent(null) as $category) {
            $count = $repo->getPartsCountRecursive($category);
            if ($count > 0) {
                $result[] = ['category' => $category, 'count' => $count];
            }
        }

        return $result;
    }

    /**
     * All parts of the category and its subcategories, sorted, at most $limit of them.
     *
     * @return list<Part>
     */
    public function partsInCategory(Category $category, int $limit = self::CATEGORY_LIMIT): array
    {
        /** @var CategoryRepository $repo */
        $repo = $this->em->getRepository(Category::class);
        $categories = array_merge([$category], $repo->getFlatList($category));

        $rows = $this->em->createQueryBuilder()
            ->select('part.id AS id', 'part.name AS name')
            ->from(Part::class, 'part')
            ->where('part.category IN (:categories)')
            ->setParameter('categories', $categories)
            ->getQuery()
            ->getArrayResult();

        return $this->loadSorted($this->candidates($rows), $limit);
    }

    /**
     * @return list<Part>
     */
    public function search(string $q, int $limit = 50): array
    {
        $q = trim($q);
        if ($q === '' || mb_strlen($q) > self::MAX_QUERY_LENGTH) {
            return [];
        }

        // '!' is the ESCAPE character of the LIKE clauses below
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($q)).'%';
        $rows = $this->em->createQueryBuilder()
            ->select('part.id AS id', 'part.name AS name')
            ->from(Part::class, 'part')
            ->leftJoin('part.tagEntities', 'tag')
            ->where("LOWER(part.name) LIKE :like ESCAPE '!'")
            ->orWhere("LOWER(part.description) LIKE :like ESCAPE '!'")
            ->orWhere("LOWER(tag.name) LIKE :like ESCAPE '!'")
            ->setParameter('like', $like)
            ->getQuery()
            ->getArrayResult();
        $candidates = $this->candidates($rows);

        $parsed = $this->parser->parse($q);
        if ($parsed !== null) {
            $candidates += $this->partsByValue($parsed);
        }

        return $this->loadSorted($candidates, $limit);
    }

    /**
     * @return array<int, string> part id => part name
     */
    private function partsByValue(ParsedValue $parsed): array
    {
        $units = $parsed->unit !== null ? [$parsed->unit] : self::ELECTRICAL_UNITS;
        $tolerance = abs($parsed->value) * self::RELATIVE_TOLERANCE;

        $rows = $this->em->createQueryBuilder()
            ->select('part.id AS id', 'part.name AS name')
            ->from(PartParameter::class, 'param')
            ->join('param.element', 'part')
            ->where('param.unit IN (:units)')
            ->andWhere('param.value_typical IS NOT NULL')
            ->andWhere('param.value_typical BETWEEN :low AND :high')
            ->setParameter('units', $units)
            ->setParameter('low', $parsed->value - $tolerance)
            ->setParameter('high', $parsed->value + $tolerance)
            ->getQuery()
            ->getArrayResult();

        return $this->candidates($rows);
    }

    /**
     * @param array<array{id: int|string, name: string}> $rows
     * @return array<int, string> part id => part name
     */
    private function candidates(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['id']] = $row['name'];
        }

        return $result;
    }

    /**
     * Sorts the candidates with only scalar queries, then loads the first $limit parts in one query, with everything
     * a result card shows (lots, their storage locations, master picture and unit) fetch-joined.
     *
     * @param array<int, string> $candidates part id => part name
     * @return list<Part>
     */
    private function loadSorted(array $candidates, int $limit): array
    {
        if ($candidates === [] || $limit < 1) {
            return [];
        }

        $ids = $this->sortIds($candidates, $this->electricalValues(array_keys($candidates)));
        $ids = array_slice($ids, 0, $limit);

        $parts = $this->em->createQueryBuilder()
            ->select('part', 'lot', 'location', 'picture', 'unit')
            ->from(Part::class, 'part')
            ->leftJoin('part.partLots', 'lot')
            ->leftJoin('lot.storage_location', 'location')
            ->leftJoin('part.master_picture_attachment', 'picture')
            ->leftJoin('part.partUnit', 'unit')
            ->where('part.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $byId = [];
        foreach ($parts as $part) {
            $byId[$part->getID()] = $part;
        }

        return array_values(array_filter(array_map(static fn (int $id): ?Part => $byId[$id] ?? null, $ids)));
    }

    /**
     * Electrical value of each part: value_typical of its first parameter (in the order the part shows them) with an
     * electrical unit.
     *
     * @param list<int> $ids
     * @return array<int, float> part id => value
     */
    private function electricalValues(array $ids): array
    {
        $values = [];
        foreach (array_chunk($ids, self::ID_CHUNK_SIZE) as $chunk) {
            $rows = $this->em->createQueryBuilder()
                ->select('IDENTITY(param.element) AS id', 'param.value_typical AS value')
                ->from(PartParameter::class, 'param')
                ->where('IDENTITY(param.element) IN (:ids)')
                ->andWhere('param.unit IN (:units)')
                ->andWhere('param.value_typical IS NOT NULL')
                ->orderBy('param.group', 'ASC')
                ->addOrderBy('param.name', 'ASC')
                ->addOrderBy('param.id', 'ASC')
                ->setParameter('ids', $chunk)
                ->setParameter('units', self::ELECTRICAL_UNITS)
                ->getQuery()
                ->getArrayResult();

            foreach ($rows as $row) {
                $values[(int) $row['id']] ??= (float) $row['value'];
            }
        }

        return $values;
    }

    /**
     * Parts with an electrical value first (ascending by value), then the rest; ties and the rest by name.
     *
     * @param array<int, string> $names part id => name
     * @param array<int, float> $values part id => electrical value
     * @return list<int>
     */
    private function sortIds(array $names, array $values): array
    {
        $ids = array_keys($names);

        usort($ids, static function (int $a, int $b) use ($names, $values): int {
            $va = $values[$a] ?? null;
            $vb = $values[$b] ?? null;
            if ($va !== null && $vb !== null && $va !== $vb) {
                return $va <=> $vb;
            }
            if (($va === null) !== ($vb === null)) {
                return $va === null ? 1 : -1;
            }

            return strnatcasecmp($names[$a], $names[$b]);
        });

        return $ids;
    }
}
