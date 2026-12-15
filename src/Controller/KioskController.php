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

namespace App\Controller;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Services\Kiosk\KioskPartFinder;
use App\Services\Wled\WledHighlightDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Touch kiosk without login: browse, search and look at parts (as the anonymous user).
 * No route here edits any master data.
 */
#[Route(path: '/quiosque')]
final class KioskController extends AbstractController
{
    public function __construct(
        private readonly KioskPartFinder $finder,
        private readonly WledHighlightDispatcher $wledDispatcher,
    ) {
    }

    #[Route(path: '', name: 'kiosk_home', methods: ['GET'])]
    public function home(): Response
    {
        $this->denyAccessUnlessGranted('@parts.read');
        $this->denyAccessUnlessGranted('@categories.read');

        return $this->render('kiosk/home.html.twig', [
            'categories' => $this->finder->topCategories(),
        ]);
    }

    #[Route(path: '/categoria/{id}', name: 'kiosk_category', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function category(Category $category): Response
    {
        $this->denyAccessUnlessGranted('read', $category);
        $this->denyAccessUnlessGranted('@parts.read');

        return $this->render('kiosk/list.html.twig', [
            'title' => $category->getName(),
            'parts' => $this->finder->partsInCategory($category),
            'query' => null,
        ]);
    }

    #[Route(path: '/busca', name: 'kiosk_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        $this->denyAccessUnlessGranted('@parts.read');

        $query = trim($request->query->getString('q'));

        return $this->render('kiosk/list.html.twig', [
            'title' => null,
            'parts' => $this->finder->search($query),
            'query' => $query,
        ]);
    }

    #[Route(path: '/peca/{id}', name: 'kiosk_part', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function part(Part $part, Request $request): Response
    {
        $this->denyAccessUnlessGranted('read', $part);

        // Only queues messages: a WLED that is off never slows the page down
        $this->wledDispatcher->dispatchForPart($part);

        $highlightableLots = array_values(array_filter(
            $part->getPartLots()->toArray(),
            fn (PartLot $lot): bool => $lot->getStorageLocation() !== null
                && $this->wledDispatcher->isHighlightable($lot->getStorageLocation()),
        ));

        return $this->render('kiosk/part.html.twig', [
            'part' => $part,
            'highlightable_lots' => $highlightableLots,
            'back_url' => $this->backUrl($request),
        ]);
    }

    #[Route(path: '/peca/{id}/acender/{lotId}', name: 'kiosk_highlight', requirements: ['id' => '\d+', 'lotId' => '\d+'], methods: ['POST'])]
    public function highlight(Part $part, int $lotId, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->denyAccessUnlessGranted('read', $part);

        if (!$this->isCsrfTokenValid('kiosk_highlight', $request->request->getString('_token'))) {
            return new JsonResponse(['dispatched' => 0], Response::HTTP_FORBIDDEN);
        }

        $lot = $em->find(PartLot::class, $lotId);
        if (!$lot instanceof PartLot || $lot->getPart()?->getID() !== $part->getID()) {
            return new JsonResponse(['dispatched' => 0]);
        }

        return new JsonResponse(['dispatched' => $this->wledDispatcher->dispatchForLot($lot)]);
    }

    /**
     * Back goes to the kiosk list the person came from (category or search), otherwise to the kiosk home.
     */
    private function backUrl(Request $request): string
    {
        $home = $this->generateUrl('kiosk_home');
        $referer = (string) $request->headers->get('referer', '');
        $prefix = $request->getSchemeAndHttpHost().$home;

        if ($referer !== '' && str_starts_with($referer, $prefix) && $referer !== $request->getUri()) {
            return $referer;
        }

        return $home;
    }
}
