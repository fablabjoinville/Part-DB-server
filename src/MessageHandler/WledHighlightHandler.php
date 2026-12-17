<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Parts\StorageLocation;
use App\Message\WledHighlightMessage;
use App\Services\Wled\WledClient;
use App\Services\Wled\WledGeometry;
use App\Settings\MiscSettings\WledSettings;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class WledHighlightHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly WledSettings $wledSettings,
        private readonly WledGeometry $geometry,
        private readonly WledClient $wled,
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
        $host = $area->host ?? $location->resolveWledHost() ?? $this->wled->resolveHost();
        if ($host === null || $host === '') {
            return;
        }

        $this->wled->highlight(
            $area,
            $this->wledSettings->highlightColor,
            $this->wledSettings->highlightEffect,
            (int) $this->wledSettings->highlightDurationS,
            $host,
        );
    }
}
