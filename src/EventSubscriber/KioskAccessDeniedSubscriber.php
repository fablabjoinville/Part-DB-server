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

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * On the touch kiosk, "access denied" is a plain kiosk screen (or JSON for the highlight endpoint): no login page,
 * no link to it and no admin layout. The kiosk routes throw AccessDeniedHttpException for this, see KioskController.
 */
final readonly class KioskAccessDeniedSubscriber implements EventSubscriberInterface
{
    private const ROUTE_PREFIX = 'kiosk_';
    private const JSON_ROUTES = ['kiosk_highlight'];

    public function __construct(private Environment $twig)
    {
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $route = (string) $event->getRequest()->attributes->get('_route', '');
        if (!$event->getThrowable() instanceof AccessDeniedHttpException || !str_starts_with($route, self::ROUTE_PREFIX)) {
            return;
        }

        if (in_array($route, self::JSON_ROUTES, true)) {
            $event->setResponse(new JsonResponse(['dispatched' => 0], Response::HTTP_FORBIDDEN));

            return;
        }

        $event->setResponse(new Response($this->twig->render('kiosk/denied.html.twig'), Response::HTTP_FORBIDDEN));
    }

    public static function getSubscribedEvents(): array
    {
        //Before the default error page is rendered
        return [KernelEvents::EXCEPTION => ['onKernelException', 10]];
    }
}
