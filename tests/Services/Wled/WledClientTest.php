<?php

declare(strict_types=1);

namespace App\Tests\Services\Wled;

use App\Message\WledRestoreMessage;
use App\MessageHandler\WledRestoreHandler;
use App\Services\Wled\WledArea;
use App\Services\Wled\WledClient;
use App\Settings\MiscSettings\WledSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class WledClientTest extends TestCase
{
    /** @var list<array{method:string, url:string, body:mixed}> */
    private array $requests = [];

    private function settings(string $host = '192.168.1.33'): WledSettings
    {
        $s = (new \ReflectionClass(WledSettings::class))->newInstanceWithoutConstructor();
        $s->wledHost = $host;
        return $s;
    }

    private function bus(): object
    {
        return new class implements MessageBusInterface {
            /** @var list<array{0:object, 1:array}> */
            public array $sent = [];
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = [$message, $stamps];
                return new Envelope($message, $stamps);
            }
        };
    }

    /**
     * @param callable(string $method, string $url): MockResponse $respond
     */
    private function http(callable $respond): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($respond) {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => isset($options['body']) ? json_decode($options['body'], true) : null];
            return $respond($method, $url);
        });
    }

    private static function ok(): MockResponse
    {
        return new MockResponse('{"success":true}');
    }

    private static function down(): MockResponse
    {
        return new MockResponse('', ['error' => 'Connection refused']);
    }

    private function client(MockHttpClient $http, object $bus, ?WledSettings $settings = null): WledClient
    {
        return new WledClient($http, $bus, $settings ?? $this->settings(), new NullLogger());
    }

    public function testHighlightPostsSegmentAndSchedulesRestore(): void
    {
        $bus = $this->bus();
        $client = $this->client($this->http(fn () => self::ok()), $bus);

        $this->assertTrue($client->highlight(new WledArea(34, 35, 1, 2, null), '#00FF00', 1, 30));

        $this->assertCount(1, $this->requests);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame('http://192.168.1.33/json/state', $this->requests[0]['url']);
        $seg = $this->requests[0]['body']['seg'][0];
        $this->assertSame(1, $seg['id']);
        $this->assertSame([34, 35, 1, 2], [$seg['start'], $seg['stop'], $seg['startY'], $seg['stopY']]);
        $this->assertSame([[0, 255, 0], [0, 0, 0]], $seg['col']);
        $this->assertSame(1, $seg['fx']);
        $this->assertTrue($seg['on']);

        $this->assertCount(1, $bus->sent);
        [$message, $stamps] = $bus->sent[0];
        $this->assertInstanceOf(WledRestoreMessage::class, $message);
        $this->assertSame('192.168.1.33', $message->host);
        $this->assertSame(['start' => 34, 'stop' => 35, 'startY' => 1, 'stopY' => 2], $message->expect);
        $this->assertInstanceOf(DelayStamp::class, $stamps[0]);
        $this->assertSame(30000, $stamps[0]->getDelay());
    }

    public function testHighlightUsesRowHostOverride(): void
    {
        $client = $this->client($this->http(fn () => self::ok()), $this->bus());
        $this->assertTrue($client->highlight(new WledArea(0, 1, 0, 1, '10.0.0.9'), '#FF6600', 0, 5));
        $this->assertSame('http://10.0.0.9/json/state', $this->requests[0]['url']);
    }

    public function testHighlightFalseWithoutHost(): void
    {
        $bus = $this->bus();
        $client = $this->client($this->http(fn () => self::ok()), $bus, $this->settings(''));
        $this->assertFalse($client->highlight(new WledArea(0, 1, 0, 1, null), '#FF6600', 0, 5));
        $this->assertSame([], $this->requests);
        $this->assertSame([], $bus->sent);
    }

    public function testHighlightFalseWhenUnreachable(): void
    {
        $bus = $this->bus();
        $client = $this->client($this->http(fn () => self::down()), $bus);
        $this->assertFalse($client->highlight(new WledArea(0, 1, 0, 1, null), '#FF6600', 0, 5));
        $this->assertSame([], $bus->sent);
    }

    public function testHighlightFalseWhenWledSaysNoSuccess(): void
    {
        $bus = $this->bus();
        $client = $this->client($this->http(fn () => new MockResponse('{"success":false}')), $bus);
        $this->assertFalse($client->highlight(new WledArea(0, 1, 0, 1, null), '#FF6600', 0, 5));
        $this->assertSame([], $bus->sent);
    }

    public function testRestoreSkipsWhenNewerHighlightExists(): void
    {
        // WLED now shows E36 (a newer highlight); the restore of E35 must not switch it off.
        $state = '{"seg":[{"id":0,"start":0,"stop":60,"startY":0,"stopY":6,"on":true},{"id":1,"start":35,"stop":36,"startY":1,"stopY":2,"on":true}]}';
        $http = $this->http(fn (string $method) => $method === 'GET' ? new MockResponse($state) : self::ok());
        $handler = new WledRestoreHandler(new NullLogger(), $http);

        $handler(new WledRestoreMessage('h', ['start' => 34, 'stop' => 35, 'startY' => 1, 'stopY' => 2]));
        $this->assertSame(['GET'], array_column($this->requests, 'method'));

        $this->requests = [];
        $handler(new WledRestoreMessage('h', ['start' => 35, 'stop' => 36, 'startY' => 1, 'stopY' => 2]));
        $this->assertSame(['GET', 'POST'], array_column($this->requests, 'method'));
        $this->assertSame(['seg' => [['id' => 1, 'on' => false]]], $this->requests[1]['body']);
    }

    public function testRestoreWithoutExpectationStillClears(): void
    {
        $handler = new WledRestoreHandler(new NullLogger(), $this->http(fn () => self::ok()));
        $handler(new WledRestoreMessage('h'));
        $this->assertSame(['POST'], array_column($this->requests, 'method'));
        $this->assertSame('http://h/json/state', $this->requests[0]['url']);
    }

    public function testRestoreOfMessageQueuedByOldVersionStillClears(): void
    {
        // Serialized before $expect existed: unserialize() leaves the property uninitialized.
        $old = unserialize('O:30:"App\\Message\\WledRestoreMessage":1:{s:4:"host";s:1:"h";}');
        $handler = new WledRestoreHandler(new NullLogger(), $this->http(fn () => self::ok()));
        $handler($old);
        $this->assertSame(['POST'], array_column($this->requests, 'method'));
    }

    public function testClearPowerBrightnessPreset(): void
    {
        $client = $this->client($this->http(fn () => self::ok()), $this->bus());
        $this->assertTrue($client->clearHighlight());
        $this->assertTrue($client->setPower(false));
        $this->assertTrue($client->setBrightness(200));
        $this->assertTrue($client->applyPreset(2));
        $this->assertSame([
            ['seg' => [['id' => 1, 'on' => false]]],
            ['on' => false],
            ['bri' => 200],
            ['ps' => 2],
        ], array_column($this->requests, 'body'));
    }

    public function testStateAndPresets(): void
    {
        $client = $this->client($this->http(fn (string $m, string $url) => str_ends_with($url, '/presets.json')
            ? new MockResponse('{"0":{},"1":{"n":"Scrolling Text"},"2":{"n":"Waving"},"3":{}}')
            : new MockResponse('{"on":true,"bri":128,"ps":1,"seg":[]}')), $this->bus());

        $this->assertSame(['on' => true, 'bri' => 128, 'ps' => 1], $client->state());
        $this->assertSame([1 => 'Scrolling Text', 2 => 'Waving'], $client->presets());
    }

    public function testStateReturnsNullWhenUnreachable(): void
    {
        $client = $this->client($this->http(fn () => self::down()), $this->bus());
        $this->assertNull($client->state());
        $this->assertSame([], $client->presets());
        $this->assertFalse($client->setPower(true));
    }
}
