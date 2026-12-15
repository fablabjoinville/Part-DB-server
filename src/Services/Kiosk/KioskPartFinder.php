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
     * @return list<Part>
     */
    public function partsInCategory(Category $category): array
    {
        /** @var CategoryRepository $repo */
        $repo = $this->em->getRepository(Category::class);
        $categories = array_merge([$category], $repo->getFlatList($category));

        $parts = $this->em->createQueryBuilder()
            ->select('part')
            ->from(Part::class, 'part')
            ->where('part.category IN (:categories)')
            ->setParameter('categories', $categories)
            ->getQuery()
            ->getResult();

        return $this->sort($parts);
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

        /** @var array<int, Part> $found */
        $found = [];

        // '!' is the ESCAPE character of the LIKE clauses below
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($q)).'%';
        $textMatches = $this->em->createQueryBuilder()
            ->select('part')
            ->from(Part::class, 'part')
            ->leftJoin('part.tagEntities', 'tag')
            ->where("LOWER(part.name) LIKE :like ESCAPE '!'")
            ->orWhere("LOWER(part.description) LIKE :like ESCAPE '!'")
            ->orWhere("LOWER(tag.name) LIKE :like ESCAPE '!'")
            ->setParameter('like', $like)
            ->getQuery()
            ->getResult();
        foreach ($textMatches as $part) {
            $found[$part->getId()] = $part;
        }

        $parsed = $this->parser->parse($q);
        if ($parsed !== null) {
            foreach ($this->partsByValue($parsed) as $part) {
                $found[$part->getId()] = $part;
            }
        }

        return array_slice($this->sort(array_values($found)), 0, max(0, $limit));
    }

    /**
     * @return list<Part>
     */
    private function partsByValue(ParsedValue $parsed): array
    {
        $units = $parsed->unit !== null ? [$parsed->unit] : self::ELECTRICAL_UNITS;
        $tolerance = abs($parsed->value) * self::RELATIVE_TOLERANCE;

        $params = $this->em->createQueryBuilder()
            ->select('param')
            ->from(PartParameter::class, 'param')
            ->where('param.unit IN (:units)')
            ->andWhere('param.value_typical IS NOT NULL')
            ->andWhere('param.value_typical BETWEEN :low AND :high')
            ->setParameter('units', $units)
            ->setParameter('low', $parsed->value - $tolerance)
            ->setParameter('high', $parsed->value + $tolerance)
            ->getQuery()
            ->getResult();

        $parts = [];
        foreach ($params as $param) {
            $part = $param->getElement();
            if ($part instanceof Part) {
                $parts[$part->getId()] = $part;
            }
        }

        return array_values($parts);
    }

    /**
     * Parts with an electrical value first (ascending by value), then the rest; ties and the rest by name.
     *
     * @param list<Part> $parts
     * @return list<Part>
     */
    private function sort(array $parts): array
    {
        $keyed = [];
        foreach ($parts as $part) {
            $keyed[] = [$this->electricalValue($part), $part];
        }

        usort($keyed, static function (array $a, array $b): int {
            if ($a[0] !== null && $b[0] !== null && $a[0] !== $b[0]) {
                return $a[0] <=> $b[0];
            }
            if (($a[0] === null) !== ($b[0] === null)) {
                return $a[0] === null ? 1 : -1;
            }

            return strnatcasecmp($a[1]->getName(), $b[1]->getName());
        });

        return array_map(static fn (array $row): Part => $row[1], $keyed);
    }

    private function electricalValue(Part $part): ?float
    {
        foreach ($part->getParameters() as $param) {
            if (in_array($param->getUnit(), self::ELECTRICAL_UNITS, true) && $param->getValueTypical() !== null) {
                return $param->getValueTypical();
            }
        }

        return null;
    }
}
