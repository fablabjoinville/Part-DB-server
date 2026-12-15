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
use App\Exceptions\StockConflictException;
use App\Services\Kiosk\KioskPartFinder;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\Wled\WledHighlightDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Touch kiosk without login: browse, search and look at parts (as the anonymous user).
 * No route here edits any master data.
 */
#[Route(path: '/quiosque')]
final class KioskController extends AbstractController
{
    /** Comment of every stock withdrawal made at the kiosk (shows up in the event log). */
    public const WITHDRAW_COMMENT = 'Retirada no quiosque';

    /** Flash message (translation key) of a failed withdrawal. */
    private const WITHDRAW_ERROR = 'kiosk.withdraw.error';

    /** After a withdrawal, the success screen goes back to the kiosk home after this many milliseconds. */
    private const SUCCESS_IDLE_TIMEOUT_MS = 5000;

    public function __construct(
        private readonly KioskPartFinder $finder,
        private readonly WledHighlightDispatcher $wledDispatcher,
        private readonly PartLotWithdrawAddHelper $withdrawHelper,
    ) {
    }

    #[Route(path: '', name: 'kiosk_home', methods: ['GET'])]
    public function home(): Response
    {
        $this->denyKioskAccessUnlessGranted('@parts.read');
        $this->denyKioskAccessUnlessGranted('@categories.read');

        return $this->render('kiosk/home.html.twig', [
            'categories' => $this->finder->topCategories(),
        ]);
    }

    #[Route(path: '/categoria/{id}', name: 'kiosk_category', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function category(Category $category): Response
    {
        $this->denyKioskAccessUnlessGranted('read', $category);
        $this->denyKioskAccessUnlessGranted('@parts.read');

        $parts = $this->finder->partsInCategory($category);

        return $this->render('kiosk/list.html.twig', [
            'title' => $category->getName(),
            'parts' => $parts,
            'query' => null,
            // The category may have more parts than the kiosk lists
            'truncated' => count($parts) >= KioskPartFinder::CATEGORY_LIMIT,
        ]);
    }

    #[Route(path: '/busca', name: 'kiosk_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        $this->denyKioskAccessUnlessGranted('@parts.read');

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
        $this->denyKioskAccessUnlessGranted('read', $part);

        $withdrawDone = $request->query->getBoolean('ok');

        // Only queues messages: a WLED that is off never slows the page down.
        // Coming back from a withdrawal (done or failed), the drawers were already lit when the part was opened.
        if (!$withdrawDone && !$this->isBackFromWithdraw($request)) {
            $this->wledDispatcher->dispatchForPart($part);
        }

        $highlightableLots = array_values(array_filter(
            $part->getPartLots()->toArray(),
            fn (PartLot $lot): bool => $lot->getStorageLocation() !== null
                && $this->wledDispatcher->isHighlightable($lot->getStorageLocation()),
        ));

        return $this->render('kiosk/part.html.twig', [
            'part' => $part,
            'highlightable_lots' => $highlightableLots,
            'withdrawable_lots' => $withdrawDone ? [] : $this->withdrawableLots($part),
            'withdraw_done' => $withdrawDone,
            'idle_timeout' => $withdrawDone ? self::SUCCESS_IDLE_TIMEOUT_MS : null,
            'back_url' => $this->backUrl($request),
        ]);
    }

    #[Route(path: '/peca/{id}/retirar', name: 'kiosk_withdraw', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function withdraw(Part $part, Request $request, EntityManagerInterface $em, CsrfTokenManagerInterface $csrf): Response
    {
        $this->denyKioskAccessUnlessGranted('read', $part);
        $this->denyKioskAccessUnlessGranted('@parts_stock.withdraw');

        $partUrl = $this->generateUrl('kiosk_part', ['id' => $part->getID()]);
        $fail = function () use ($partUrl): Response {
            $this->addFlash('error', self::WITHDRAW_ERROR);

            return $this->redirect($partUrl);
        };

        $tokenId = 'kiosk_withdraw_'.$part->getID();
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            return $fail();
        }

        //Whole pieces only: "3" is fine, "0", "-1", "1.5" or "abc" are not
        $rawAmount = $request->request->getString('amount');
        $rawLot = $request->request->getString('lot');
        if (!ctype_digit($rawAmount) || !ctype_digit($rawLot) || (int) $rawAmount < 1) {
            return $fail();
        }
        $amount = (int) $rawAmount;

        $lot = $em->find(PartLot::class, (int) $rawLot);
        if (!$lot instanceof PartLot || $lot->getPart()?->getID() !== $part->getID()) {
            return $fail();
        }
        $this->denyKioskAccessUnlessGranted('withdraw', $lot);

        try {
            //The lot is locked and reloaded first, so the checks see its current amount and reservations
            $done = $this->withdrawHelper->withLockedLots([$lot], function () use ($lot, $amount): bool {
                if (!$this->withdrawHelper->canWithdraw($lot) || $amount > $lot->getWithdrawableAmount()) {
                    return false;
                }
                $this->withdrawHelper->withdraw($lot, $amount, self::WITHDRAW_COMMENT);

                return true;
            });
        } catch (StockConflictException) {
            //E.g. the lot was deleted or its stock reserved by a concurrent request
            $done = false;
        }

        if (!$done) {
            return $fail();
        }

        //A second tap (or a resent POST) with the same token must not withdraw again
        $csrf->refreshToken($tokenId);
        $this->addFlash('success', 'kiosk.withdraw.success');

        return $this->redirect($partUrl.'?ok=1');
    }

    #[Route(path: '/peca/{id}/acender/{lotId}', name: 'kiosk_highlight', requirements: ['id' => '\d+', 'lotId' => '\d+'], methods: ['POST'])]
    public function highlight(Part $part, int $lotId, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->denyKioskAccessUnlessGranted('read', $part);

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
     * Like denyAccessUnlessGranted(), but always answers 403: for the anonymous kiosk user, the normal access denied
     * handling would ask for a login (401 / login page), which makes no sense on a touch screen without keyboard.
     * KioskAccessDeniedSubscriber renders the 403 as a kiosk screen (JSON for the highlight endpoint).
     */
    private function denyKioskAccessUnlessGranted(string $attribute, mixed $subject = null): void
    {
        if (!$this->isGranted($attribute, $subject)) {
            throw new AccessDeniedHttpException();
        }
    }

    /**
     * A failed withdrawal redirects back to the part with an error flash message (see withdraw()).
     */
    private function isBackFromWithdraw(Request $request): bool
    {
        if (!$request->hasSession()) {
            return false;
        }
        $session = $request->getSession();
        if (!$session instanceof FlashBagAwareSessionInterface) {
            return false;
        }

        return in_array(self::WITHDRAW_ERROR, $session->getFlashBag()->peek('error'), true);
    }

    /**
     * Lots the kiosk can withdraw whole pieces from: stock is known, at least one piece is not reserved,
     * and the current (anonymous) user may withdraw from it.
     *
     * @return PartLot[]
     */
    private function withdrawableLots(Part $part): array
    {
        return array_values(array_filter(
            $part->getPartLots()->toArray(),
            fn (PartLot $lot): bool => $this->withdrawHelper->canWithdraw($lot)
                && floor($lot->getWithdrawableAmount()) >= 1
                && $this->isGranted('withdraw', $lot),
        ));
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
