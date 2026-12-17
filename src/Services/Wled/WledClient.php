<?php

declare(strict_types=1);

namespace App\Services\Wled;

use App\Message\WledRestoreMessage;
use App\Settings\MiscSettings\WledSettings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The only place that talks HTTP to the WLED controller (JSON API).
 * Every method answers false / null / [] when the controller can not be reached, it never throws.
 * Not final: the controller tests swap it for a fake.
 */
class WledClient
{
    /** Segment 1 of the WLED config is "ELECTRODRAWER", the highlight layer. */
    public const SEGMENT = 1;
    private const ACTION_TIMEOUT = 3;
    private const READ_TIMEOUT = 2;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly MessageBusInterface $bus,
        private readonly WledSettings $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function resolveHost(?WledArea $area = null): ?string
    {
        $host = $area?->host ?? trim($this->settings->wledHost);
        return $host !== '' ? $host : null;
    }

    /**
     * Lights the area on segment 1 and schedules switching it off after $durationS seconds.
     */
    public function highlight(WledArea $area, string $color, int $effect, int $durationS, ?string $host = null): bool
    {
        $host ??= $this->resolveHost($area);
        if ($host === null) {
            return false;
        }

        $ok = $this->post($host, ['seg' => [[
            'id' => self::SEGMENT,
            'start' => $area->startX,
            'stop' => $area->stopX,
            'startY' => $area->startY,
            'stopY' => $area->stopY,
            'col' => [self::hexToRgb($color), [0, 0, 0]],
            'fx' => $effect,
            'sx' => 60,
            'on' => true,
            'bri' => 255,
        ]]]);
        if (!$ok) {
            return false;
        }

        $this->bus->dispatch(
            new WledRestoreMessage($host, ['start' => $area->startX, 'stop' => $area->stopX, 'startY' => $area->startY, 'stopY' => $area->stopY]),
            [new DelayStamp(max(1, $durationS) * 1000)]
        );

        return true;
    }

    public function clearHighlight(?string $host = null): bool
    {
        $host ??= $this->resolveHost();
        return $host !== null && $this->post($host, ['seg' => [['id' => self::SEGMENT, 'on' => false]]]);
    }

    public function setPower(bool $on): bool
    {
        return $this->postDefault(['on' => $on]);
    }

    public function setBrightness(int $bri): bool
    {
        return $this->postDefault(['bri' => $bri]);
    }

    public function applyPreset(int $id): bool
    {
        return $this->postDefault(['ps' => $id]);
    }

    /**
     * @return array{on:bool, bri:int, ps:int}|null null when the controller can not be reached
     */
    public function state(): ?array
    {
        $data = $this->get('/json/state');
        if ($data === null) {
            return null;
        }
        return ['on' => (bool) ($data['on'] ?? false), 'bri' => (int) ($data['bri'] ?? 0), 'ps' => (int) ($data['ps'] ?? -1)];
    }

    /**
     * @return array<int, string> preset id => name
     */
    public function presets(): array
    {
        $presets = [];
        foreach ($this->get('/presets.json') ?? [] as $id => $preset) {
            if ((int) $id > 0 && is_array($preset) && is_string($preset['n'] ?? null) && $preset['n'] !== '') {
                $presets[(int) $id] = $preset['n'];
            }
        }
        return $presets;
    }

    private function postDefault(array $payload): bool
    {
        $host = $this->resolveHost();
        return $host !== null && $this->post($host, $payload);
    }

    private function post(string $host, array $payload): bool
    {
        try {
            $data = $this->http->request('POST', "http://{$host}/json/state", ['json' => $payload, 'timeout' => self::ACTION_TIMEOUT])->toArray();
            if (($data['success'] ?? false) === true) {
                return true;
            }
            $this->logger->error('WLED API returned non-success', ['host' => $host, 'response' => $data]);
        } catch (\Throwable $e) {
            $this->logger->error('WLED HTTP request failed for host "{host}": {msg}', ['host' => $host, 'msg' => $e->getMessage()]);
        }
        return false;
    }

    private function get(string $path): ?array
    {
        $host = $this->resolveHost();
        if ($host === null) {
            return null;
        }
        try {
            return $this->http->request('GET', "http://{$host}{$path}", ['timeout' => self::READ_TIMEOUT, 'max_duration' => self::READ_TIMEOUT])->toArray();
        } catch (\Throwable $e) {
            $this->logger->warning('WLED read failed for host "{host}": {msg}', ['host' => $host, 'msg' => $e->getMessage()]);
            return null;
        }
    }

    /** @return array{int, int, int} */
    private static function hexToRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }
}
