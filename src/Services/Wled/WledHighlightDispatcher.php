<?php

declare(strict_types=1);

namespace App\Services\Wled;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Message\WledHighlightMessage;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues WLED highlight messages (never calls WLED directly).
 */
class WledHighlightDispatcher
{
    public function __construct(private readonly MessageBusInterface $messageBus)
    {
    }

    /**
     * Dispatches a WledHighlightMessage for every lot of the part that has a
     * highlightable storage location. Returns the number of messages dispatched.
     */
    public function dispatchForPart(Part $part): int
    {
        $count = 0;
        foreach ($part->getPartLots() as $lot) {
            $count += $this->dispatchForLot($lot);
        }
        return $count;
    }

    /**
     * Dispatches a message for a single lot. Returns 0 or 1.
     */
    public function dispatchForLot(PartLot $lot): int
    {
        $location = $lot->getStorageLocation();
        $part = $lot->getPart();
        if (!$location instanceof StorageLocation || $part === null || !$this->isHighlightable($location)) {
            return 0;
        }
        $this->messageBus->dispatch(new WledHighlightMessage($part->getID(), $location->getID()));
        return 1;
    }

    public function isHighlightable(StorageLocation $location): bool
    {
        if ($location->getWledLedStart() !== null) {
            return true;
        }
        return (bool) preg_match('/^[A-Za-z]+\d+$/i', trim($location->getName() ?? ''));
    }
}
