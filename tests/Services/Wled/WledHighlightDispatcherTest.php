<?php

declare(strict_types=1);

namespace App\Tests\Services\Wled;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Message\WledHighlightMessage;
use App\Services\Wled\WledHighlightDispatcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class WledHighlightDispatcherTest extends TestCase
{
    private function setId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setValue($entity, $id);
    }

    private function location(string $name, int $id): StorageLocation
    {
        $loc = new StorageLocation();
        $loc->setName($name);
        $this->setId($loc, $id);
        return $loc;
    }

    private function bus(): object
    {
        return new class implements MessageBusInterface {
            public array $messages = [];
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->messages[] = $message;
                return new Envelope($message);
            }
        };
    }

    public function testDispatchForPartOnlyHighlightableLots(): void
    {
        $part = new Part();
        $this->setId($part, 7);
        $e35 = $this->location('E35', 11);
        $shelf = $this->location('Prateleira', 12);
        foreach ([$e35, $shelf, null] as $loc) {
            $lot = new PartLot();
            $lot->setStorageLocation($loc);
            $part->addPartLot($lot);
        }

        $bus = $this->bus();
        $dispatcher = new WledHighlightDispatcher($bus);

        $this->assertSame(1, $dispatcher->dispatchForPart($part));
        $this->assertCount(1, $bus->messages);
        $this->assertInstanceOf(WledHighlightMessage::class, $bus->messages[0]);
        $this->assertSame(7, $bus->messages[0]->partId);
        $this->assertSame(11, $bus->messages[0]->storageLocationId);

        $this->assertFalse($dispatcher->isHighlightable($shelf));
        $shelf->setWledLedStart(3);
        $this->assertTrue($dispatcher->isHighlightable($shelf));
    }

    public function testDispatchForLot(): void
    {
        $part = new Part();
        $this->setId($part, 7);
        $bus = $this->bus();
        $dispatcher = new WledHighlightDispatcher($bus);

        $noLoc = new PartLot();
        $part->addPartLot($noLoc);
        $this->assertSame(0, $dispatcher->dispatchForLot($noLoc));

        $lot = new PartLot();
        $lot->setStorageLocation($this->location('E35', 11));
        $part->addPartLot($lot);
        $this->assertSame(1, $dispatcher->dispatchForLot($lot));
        $this->assertCount(1, $bus->messages);
    }
}
