<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\UserSystem\User;
use App\Services\Wled\WledArea;
use App\Services\Wled\WledClient;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Records every call instead of talking to a WLED controller.
 */
final class FakeWledClient extends WledClient
{
    /** @var list<array{0:string, 1:array}> */
    public array $calls = [];
    public bool $result = true;
    public ?array $state = ['on' => true, 'bri' => 128, 'ps' => 1];
    public array $presets = [1 => 'Scrolling Text', 2 => 'Waving'];

    public function __construct()
    {
    }

    public function resolveHost(?WledArea $area = null): ?string
    {
        return '192.168.1.33';
    }

    public function highlight(WledArea $area, string $color, int $effect, int $durationS, ?string $host = null): bool
    {
        $this->calls[] = ['highlight', [$area, $color, $effect, $durationS]];
        return $this->result;
    }

    public function clearHighlight(?string $host = null): bool
    {
        $this->calls[] = ['clearHighlight', []];
        return $this->result;
    }

    public function setPower(bool $on): bool
    {
        $this->calls[] = ['setPower', [$on]];
        return $this->result;
    }

    public function setBrightness(int $bri): bool
    {
        $this->calls[] = ['setBrightness', [$bri]];
        return $this->result;
    }

    public function applyPreset(int $id): bool
    {
        $this->calls[] = ['applyPreset', [$id]];
        return $this->result;
    }

    public function state(): ?array
    {
        return $this->state;
    }

    public int $presetsCalls = 0;

    public function presets(): array
    {
        $this->presetsCalls++;
        return $this->presets;
    }
}

final class ElectrodrawerControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private FakeWledClient $wled;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->wled = new FakeWledClient();
        static::getContainer()->set(WledClient::class, $this->wled);
    }

    private function login(): void
    {
        $user = static::getContainer()->get('doctrine')->getManager()
            ->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $this->client->loginUser($user);
    }

    private function page(): Crawler
    {
        $this->login();
        return $this->client->request('GET', '/pt_BR/gaveteira');
    }

    private function token(): string
    {
        return $this->page()->filter('[data-pages--electrodrawer-token-value]')->attr('data-pages--electrodrawer-token-value');
    }

    private function post(string $path, array $fields): ?array
    {
        $this->client->request('POST', '/pt_BR/gaveteira/'.$path, $fields);
        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function trans(string $key): string
    {
        $text = static::getContainer()->get(TranslatorInterface::class)->trans($key, [], 'messages', 'pt_BR');
        $this->assertNotSame($key, $text, "missing translation $key");
        return $text;
    }

    public function testAnonymousIsDenied(): void
    {
        $this->client->request('GET', '/pt_BR/gaveteira');
        $this->assertContains($this->client->getResponse()->getStatusCode(), [302, 401, 403]);

        $this->client->request('POST', '/pt_BR/gaveteira/acender', ['target' => 'E35']);
        $this->assertNotSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertSame([], $this->wled->calls);
    }

    public function testPageRendersGrid(): void
    {
        $crawler = $this->page();
        $this->assertResponseIsSuccessful();
        $this->assertCount(6, $crawler->filter('[data-electrodrawer-row]'));
        $this->assertCount(1, $crawler->filter('[data-target-name="A12"]'));
        $this->assertCount(0, $crawler->filter('[data-target-name="A13"]'));
        $this->assertCount(60, $crawler->filter('[data-electrodrawer-row="F"] .electrodrawer-cell[data-target-name]'));
        $this->assertSelectorTextContains('select[name="preset"]', 'Scrolling Text');
        $this->assertSelectorTextContains('h1, .card-header', $this->trans('electrodrawer.title'));
    }

    public function testPageRendersWhenWledOffline(): void
    {
        $this->wled->state = null;
        $this->wled->presets = [];
        $this->page();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', $this->trans('electrodrawer.offline'));
    }

    public function testOfflinePageAsksWledOnlyOnce(): void
    {
        $this->wled->state = null;
        $this->page();
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $this->wled->presetsCalls);
    }

    public function testRememberedLoginIsEnough(): void
    {
        // Same as KernelBrowser::loginUser(), but with a remember-me token (user came back through the cookie)
        $user = static::getContainer()->get('doctrine')->getManager()
            ->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $token = new \Symfony\Component\Security\Core\Authentication\Token\RememberMeToken($user, 'main');
        $session = static::getContainer()->get('session.factory')->createSession();
        $session->set('_security_main', serialize($token));
        $session->save();
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie($session->getName(), $session->getId()));

        $this->client->request('GET', '/pt_BR/gaveteira');
        $this->assertResponseIsSuccessful();
    }

    public function testLightCell(): void
    {
        $token = $this->token();
        $this->assertSame(['ok' => true], $this->post('acender', ['_token' => $token, 'target' => 'E35', 'color' => '#00FF00', 'effect' => '1', 'duration' => '30']));
        $this->assertEquals([['highlight', [new WledArea(34, 35, 1, 2, null), '#00FF00', 1, 30]]], $this->wled->calls);
    }

    public function testLightRow(): void
    {
        $token = $this->token();
        $this->assertSame(['ok' => true], $this->post('acender', ['_token' => $token, 'target' => 'A', 'color' => '#FF6600', 'effect' => '0', 'duration' => '5']));
        $this->assertEquals([['highlight', [new WledArea(0, 60, 5, 6, null), '#FF6600', 0, 5]]], $this->wled->calls);
    }

    public function testLightRejectsInvalidTarget(): void
    {
        $token = $this->token();
        foreach (['Z99', 'E61', 'A13', 'xx', ''] as $target) {
            $this->post('acender', ['_token' => $token, 'target' => $target, 'color' => '#FF6600', 'effect' => '0', 'duration' => '5']);
            $this->assertResponseStatusCodeSame(400, $target);
        }
        $this->assertSame([], $this->wled->calls);
    }

    public function testLightRejectsInvalidOptions(): void
    {
        $token = $this->token();
        $base = ['_token' => $token, 'target' => 'E35', 'color' => '#FF6600', 'effect' => '0', 'duration' => '5'];
        foreach ([['color' => '#GGG'], ['color' => 'FF6600'], ['effect' => '-1'], ['effect' => '187'], ['effect' => 'x'], ['duration' => '0'], ['duration' => '256']] as $bad) {
            $this->post('acender', array_merge($base, $bad));
            $this->assertResponseStatusCodeSame(400, json_encode($bad));
        }
        $this->assertSame([], $this->wled->calls);
    }

    public function testLightWledFailure(): void
    {
        $token = $this->token();
        $this->wled->result = false;
        $json = $this->post('acender', ['_token' => $token, 'target' => 'E35', 'color' => '#FF6600', 'effect' => '0', 'duration' => '5']);
        $this->assertResponseIsSuccessful();
        $this->assertFalse($json['ok']);
        $this->assertSame($this->trans('electrodrawer.error.wled'), $json['error']);
    }

    public function testBadCsrfIs403(): void
    {
        $this->login();
        $this->assertSame(['ok' => false], $this->post('apagar', ['_token' => 'wrong']));
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame([], $this->wled->calls);
    }

    public function testPowerBrightnessPresetClear(): void
    {
        $token = $this->token();
        $this->assertSame(['ok' => true], $this->post('energia', ['_token' => $token, 'on' => '0']));
        $this->assertSame(['ok' => true], $this->post('brilho', ['_token' => $token, 'bri' => '200']));
        $this->assertSame(['ok' => true], $this->post('preset', ['_token' => $token, 'id' => '2']));
        $this->assertSame(['ok' => true], $this->post('apagar', ['_token' => $token]));
        $this->assertSame([
            ['setPower', [false]],
            ['setBrightness', [200]],
            ['applyPreset', [2]],
            ['clearHighlight', []],
        ], $this->wled->calls);

        $this->post('brilho', ['_token' => $token, 'bri' => '300']);
        $this->assertResponseStatusCodeSame(400);
        $this->post('preset', ['_token' => $token, 'id' => '0']);
        $this->assertResponseStatusCodeSame(400);
        $this->post('energia', ['_token' => $token, 'on' => 'talvez']);
        $this->assertResponseStatusCodeSame(400);
        $this->assertCount(4, $this->wled->calls);
    }
}
