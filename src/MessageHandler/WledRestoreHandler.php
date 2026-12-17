<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\WledRestoreMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsMessageHandler]
final class WledRestoreHandler
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly HttpClientInterface $httpClient,
    ) {}

    public function __invoke(WledRestoreMessage $message): void
    {
        try {
            // ?? also covers messages serialized before $expect existed (unserialize leaves it uninitialized)
            $expect = $message->expect ?? null;
            if ($expect !== null && !$this->segmentStillShows($message->host, $expect)) {
                return;
            }
            $response = $this->httpClient->request('POST', "http://{$message->host}/json/state", [
                'json'    => ['seg' => [['id' => 1, 'on' => false]]],
                'timeout' => 5,
            ]);
            $response->toArray();
        } catch (\Throwable $e) {
            $this->logger->error('WLED restore failed for host "{host}": {msg}', [
                'host' => $message->host,
                'msg'  => $e->getMessage(),
            ]);
        }
    }

    /**
     * WLED itself is the shared state: if segment 1 now covers another area, a newer highlight
     * replaced ours and must keep running until its own restore.
     */
    private function segmentStillShows(string $host, array $expect): bool
    {
        $state = $this->httpClient->request('GET', "http://{$host}/json/state", ['timeout' => 5])->toArray();
        foreach ($state['seg'] ?? [] as $seg) {
            if (($seg['id'] ?? null) === 1) {
                foreach (['start', 'stop', 'startY', 'stopY'] as $key) {
                    if (($seg[$key] ?? null) !== $expect[$key]) {
                        return false;
                    }
                }
                return true;
            }
        }
        return false;
    }
}
