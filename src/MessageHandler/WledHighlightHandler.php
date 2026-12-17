<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Parts\StorageLocation;
use App\Message\WledHighlightMessage;
use App\Message\WledRestoreMessage;
use App\Services\Wled\WledGeometry;
use App\Settings\MiscSettings\WledSettings;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsMessageHandler]
final class WledHighlightHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly WledSettings $wledSettings,
        private readonly HttpClientInterface $httpClient,
        private readonly MessageBusInterface $messageBus,
        private readonly WledGeometry $geometry,
    ) {}

    public function __invoke(WledHighlightMessage $message): void
    {
        $location = $this->em->find(StorageLocation::class, $message->storageLocationId);
        if (!$location instanceof StorageLocation) {
            return;
        }

        $area = $this->geometry->forLocation($location);
        if ($area === null) {
            $this->logger->warning('Cannot resolve WLED segment for location "{name}" (id={id})', [
                'name' => $location->getName(),
                'id'   => $location->getID(),
            ]);
            return;
        }

        // Host priority: per-row config override > entity tree > system default
        $host = $area->host ?? $location->resolveWledHost() ?? $this->wledSettings->wledHost;
        if (!$host) {
            return;
        }

        [$r, $g, $b] = $this->hexToRgb($this->wledSettings->highlightColor);
        $durationS = max(1, (int) $this->wledSettings->highlightDurationS);

        $payload = [
            'seg' => [[
                'id'     => 1,
                'start'  => $area->startX,
                'stop'   => $area->stopX,
                'startY' => $area->startY,
                'stopY'  => $area->stopY,
                'col'    => [[$r, $g, $b], [0, 0, 0]],
                'fx'     => $this->wledSettings->highlightEffect,
                'sx'     => 60,
                'on'     => true,
                'bri'    => 255,
            ]],
        ];

        try {
            $response = $this->httpClient->request('POST', "http://{$host}/json/state", [
                'json'    => $payload,
                'timeout' => 5,
            ]);
            $data = $response->toArray();
            if (!($data['success'] ?? false)) {
                $this->logger->error('WLED API returned non-success for location "{name}"', [
                    'name'     => $location->getName(),
                    'response' => $data,
                ]);
                return;
            }
        } catch (\Throwable $e) {
            $this->logger->error('WLED HTTP request failed for location "{name}": {msg}', [
                'name' => $location->getName(),
                'msg'  => $e->getMessage(),
            ]);
            return;
        }

        // Schedule restore (turn segment 1 off) after the highlight duration
        $this->messageBus->dispatch(
            new WledRestoreMessage($host),
            [new DelayStamp($durationS * 1000)]
        );
    }

    private function hexToRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2)),
        ];
    }
}
