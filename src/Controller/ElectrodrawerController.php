<?php

declare(strict_types=1);

namespace App\Controller;

use App\Services\Wled\DrawerGridBuilder;
use App\Services\Wled\WledClient;
use App\Services\Wled\WledGeometry;
use App\Settings\MiscSettings\WledSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Gaveteira" page: light drawers and rows of the Electrodrawer cabinet by hand and control the WLED panel.
 * Logged-in users only, remember-me included (never the anonymous kiosk user). All WLED calls go through WledClient on the server.
 */
#[Route(path: '/gaveteira')]
final class ElectrodrawerController extends AbstractController
{
    private const CSRF_ID = 'electrodrawer';

    public function __construct(
        private readonly WledClient $wled,
        private readonly WledGeometry $geometry,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '', name: 'electrodrawer_index', methods: ['GET'])]
    public function index(DrawerGridBuilder $gridBuilder, WledSettings $settings): Response
    {
        $this->denyAccess();

        $grid = $gridBuilder->build();
        // Unreachable WLED: do not wait for a second timeout
        $state = $this->wled->state();

        return $this->render('tools/electrodrawer/electrodrawer.html.twig', [
            'grid' => $grid,
            'rowConfigInvalid' => $grid === [],
            'state' => $state,
            'presets' => $state === null ? [] : $this->wled->presets(),
            'host' => $this->wled->resolveHost(),
            'defaults' => [
                'color' => strtoupper($settings->highlightColor),
                'effect' => $settings->highlightEffect,
                'duration' => $settings->highlightDurationS,
            ],
        ]);
    }

    #[Route(path: '/acender', name: 'electrodrawer_light', methods: ['POST'])]
    public function light(Request $request): JsonResponse
    {
        return $this->action($request, function (Request $r): ?bool {
            $target = $r->request->getString('target');
            $area = strlen($target) === 1 ? $this->geometry->row($target) : $this->geometry->cell($target);
            $color = $r->request->getString('color');
            $effect = $this->intInRange($r->request->getString('effect'), 0, 186);
            $duration = $this->intInRange($r->request->getString('duration'), 1, 255);
            if ($area === null || !preg_match('/^#[0-9A-Fa-f]{6}$/', $color) || $effect === null || $duration === null) {
                return null;
            }
            return $this->wled->highlight($area, strtoupper($color), $effect, $duration);
        });
    }

    #[Route(path: '/apagar', name: 'electrodrawer_clear', methods: ['POST'])]
    public function clear(Request $request): JsonResponse
    {
        return $this->action($request, fn (): bool => $this->wled->clearHighlight());
    }

    #[Route(path: '/energia', name: 'electrodrawer_power', methods: ['POST'])]
    public function power(Request $request): JsonResponse
    {
        return $this->action($request, function (Request $r): ?bool {
            $on = $r->request->getString('on');
            return in_array($on, ['0', '1'], true) ? $this->wled->setPower($on === '1') : null;
        });
    }

    #[Route(path: '/brilho', name: 'electrodrawer_brightness', methods: ['POST'])]
    public function brightness(Request $request): JsonResponse
    {
        return $this->action($request, function (Request $r): ?bool {
            $bri = $this->intInRange($r->request->getString('bri'), 0, 255);
            return $bri === null ? null : $this->wled->setBrightness($bri);
        });
    }

    #[Route(path: '/preset', name: 'electrodrawer_preset', methods: ['POST'])]
    public function preset(Request $request): JsonResponse
    {
        return $this->action($request, function (Request $r): ?bool {
            $id = $this->intInRange($r->request->getString('id'), 1, 250);
            return $id === null ? null : $this->wled->applyPreset($id);
        });
    }

    /**
     * Access and CSRF check, then runs $command: null = invalid input (400), false = WLED failed (200, ok false).
     *
     * @param callable(Request): ?bool $command
     */
    private function action(Request $request, callable $command): JsonResponse
    {
        $this->denyAccess();
        if (!$this->isCsrfTokenValid(self::CSRF_ID, $request->request->getString('_token'))) {
            return new JsonResponse(['ok' => false], Response::HTTP_FORBIDDEN);
        }

        $result = $command($request);
        if ($result === null) {
            return new JsonResponse(['ok' => false, 'error' => $this->translator->trans('electrodrawer.error.invalid')], Response::HTTP_BAD_REQUEST);
        }
        if ($result === false) {
            $key = $this->wled->resolveHost() === null ? 'electrodrawer.error.no_host' : 'electrodrawer.error.wled';
            return new JsonResponse(['ok' => false, 'error' => $this->translator->trans($key)]);
        }

        return new JsonResponse(['ok' => true]);
    }

    private function denyAccess(): void
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $this->denyAccessUnlessGranted('@storelocations.read');
    }

    private function intInRange(string $value, int $min, int $max): ?int
    {
        if (!preg_match('/^-?\d{1,4}$/', $value)) {
            return null;
        }
        $int = (int) $value;
        return $int >= $min && $int <= $max ? $int : null;
    }
}
