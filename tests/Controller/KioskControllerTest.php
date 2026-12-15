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

namespace App\Tests\Controller;

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\StorageLocation;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use App\Message\WledHighlightMessage;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Group('slow')]
#[Group('DB')]
final class KioskControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private Category $category;
    private Part $resistor;
    private Part $bare;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $tester = new CommandTester((new Application(self::$kernel))->find('partdb:kiosk:setup-permissions'));
        $tester->execute([]);

        $em = self::getContainer()->get(EntityManagerInterface::class);

        $this->category = (new Category())->setName('Quiosque Resistores');
        $em->persist($this->category);

        $location = (new StorageLocation())->setName('E35');
        $em->persist($location);

        $this->resistor = (new Part())->setName('Resistor 4,7 kΩ ±5%')->setCategory($this->category);
        $param = new PartParameter();
        $param->setName('Resistência');
        $param->setValueTypical(4700.0);
        $param->setUnit('Ω');
        $this->resistor->addParameter($param);
        $lot = (new PartLot())->setStorageLocation($location)->setAmount(120);
        $this->resistor->addPartLot($lot);
        $em->persist($this->resistor);

        $this->bare = (new Part())->setName('Peça sem nada')->setCategory($this->category);
        $em->persist($this->bare);

        $em->flush();
    }

    public function testHomeShowsTopCategories(): void
    {
        $crawler = $this->client->request('GET', '/pt_BR/quiosque');

        $this->assertResponseIsSuccessful();
        $tile = $crawler->filter('[data-kiosk-category="'.$this->category->getID().'"]');
        $this->assertCount(1, $tile);
        $this->assertStringContainsString('Quiosque Resistores', $tile->text());
        $this->assertStringContainsString('2', $tile->filter('.kiosk-count')->text());
    }

    public function testCategoryListsParts(): void
    {
        $this->client->request('GET', '/pt_BR/quiosque/categoria/'.$this->category->getID());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Resistor 4,7 kΩ ±5%');
        $this->assertSelectorTextContains('body', 'Peça sem nada');
    }

    public function testSearchPage(): void
    {
        $this->client->request('GET', '/pt_BR/quiosque/busca?q=4k7');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('4,7 kΩ', (string) $this->client->getResponse()->getContent());
    }

    public function testSearchHandlesEmptyInput(): void
    {
        $this->client->request('GET', '/pt_BR/quiosque/busca?q=');
        $this->assertResponseIsSuccessful();
    }

    public function testSearchQueryIsEscaped(): void
    {
        $crawler = $this->client->request('GET', '/pt_BR/quiosque/busca?q='.rawurlencode('<b>x</b>'));

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('main b'));
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', (string) $this->client->getResponse()->getContent());
    }

    public function testPartPageDispatchesHighlight(): void
    {
        $this->client->request('GET', '/pt_BR/quiosque/peca/'.$this->resistor->getID());

        $this->assertResponseIsSuccessful();
        $sent = self::getContainer()->get('messenger.transport.async')->getSent();
        $messages = array_filter($sent, static fn ($env) => $env->getMessage() instanceof WledHighlightMessage);
        $this->assertCount(1, $messages);
        $this->assertSelectorTextContains('body', '120');
    }

    public function testPartPageWithoutImageOrLots(): void
    {
        $this->client->request('GET', '/pt_BR/quiosque/peca/'.$this->bare->getID());

        $this->assertResponseIsSuccessful();
        $notCounted = self::getContainer()->get(TranslatorInterface::class)
            ->trans('kiosk.stock.not_counted', [], 'messages', 'pt_BR');
        $this->assertNotSame('kiosk.stock.not_counted', $notCounted);
        $this->assertSelectorTextContains('body', $notCounted);
    }

    public function testPartPageShowsParameters(): void
    {
        $this->client->request('GET', '/pt_BR/quiosque/peca/'.$this->resistor->getID());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.kiosk-params', 'Resistência');
        $this->assertSelectorTextContains('.kiosk-params', '4,7 kΩ');
    }

    public function testPartPageWithoutLocationSaysDrawerNotRegistered(): void
    {
        $this->client->request('GET', '/pt_BR/quiosque/peca/'.$this->bare->getID());

        $this->assertResponseIsSuccessful();
        $text = self::getContainer()->get(TranslatorInterface::class)
            ->trans('kiosk.location.not_registered', [], 'messages', 'pt_BR');
        $this->assertNotSame('kiosk.location.not_registered', $text);
        $this->assertSelectorTextContains('body', $text);
        $this->assertSelectorNotExists('.kiosk-params');
    }

    public function testHighlightEndpointRequiresCsrfAndReturnsJson(): void
    {
        $lot = $this->resistor->getPartLots()->first();
        $crawler = $this->client->request('GET', '/pt_BR/quiosque/peca/'.$this->resistor->getID());
        $token = $crawler->filter('[data-kiosk--highlight-token-value]')->attr('data-kiosk--highlight-token-value');

        $this->client->request('POST', '/pt_BR/quiosque/peca/'.$this->resistor->getID().'/acender/'.$lot->getID(), ['_token' => $token]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['dispatched' => 1], json_decode((string) $this->client->getResponse()->getContent(), true));

        $this->client->request('POST', '/pt_BR/quiosque/peca/'.$this->resistor->getID().'/acender/'.$lot->getID(), ['_token' => 'wrong']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testKioskHasNoAdminChrome(): void
    {
        foreach (['/pt_BR/quiosque', '/pt_BR/quiosque/peca/'.$this->resistor->getID()] as $url) {
            $this->client->request('GET', $url);
            $content = (string) $this->client->getResponse()->getContent();
            $this->assertResponseIsSuccessful();
            $this->assertStringNotContainsString('id="navbar"', $content);
            $this->assertStringNotContainsString('sidebar', $content);
        }
    }

    public function testAnonymousCannotEdit(): void
    {
        $this->client->request('GET', '/pt_BR/part/'.$this->resistor->getID().'/edit');

        $this->assertNotSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    private function setAnonymousPermission(string $permission, string $operation, ?bool $value): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $anonymous = $em->find(User::class, User::ID_ANONYMOUS);
        self::getContainer()->get(PermissionManager::class)->setPermission($anonymous, $permission, $operation, $value);
        $em->flush();
    }

    private function addParts(int $count): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $category = $em->getReference(Category::class, $this->category->getID());
        $unit = (new MeasurementUnit())->setName('Quiosque unidade '.uniqid('', true));
        $em->persist($unit);
        for ($i = 0; $i < $count; $i++) {
            $location = (new StorageLocation())->setName('Gaveta '.uniqid('', true));
            $em->persist($location);
            $part = (new Part())->setName('Resistor extra '.uniqid('', true))->setCategory($category);
            $part->setPartUnit($unit);
            $param = new PartParameter();
            $param->setName('Resistência');
            $param->setValueTypical(1000.0 + $i);
            $param->setUnit('Ω');
            $part->addParameter($param);
            $part->addPartLot((new PartLot())->setStorageLocation($location)->setAmount(10));
            $part->addPartLot((new PartLot())->setStorageLocation($location)->setAmount(5));
            $em->persist($part);
        }
        $em->flush();
        // Like in production, every request starts without the parts loaded
        $em->clear();
    }

    private function queryCount(string $url): int
    {
        // The kernel is not rebooted between requests, so forget the queries of the test setup and earlier requests
        self::getContainer()->get('doctrine.debug_data_holder')->reset();
        $this->client->enableProfiler();
        $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        $queries = $this->client->getProfile()->getCollector('db')->getQueries()['default'] ?? [];

        return count($queries);
    }

    public function testListPagesUseABoundedNumberOfQueries(): void
    {
        foreach (['/pt_BR/quiosque/categoria/'.$this->category->getID(), '/pt_BR/quiosque/busca?q=Resistor'] as $url) {
            $this->addParts(3);
            // Warm-up: the first request of a client also loads things that are cached afterwards
            $this->queryCount($url);
            $few = $this->queryCount($url);
            $this->addParts(15);
            $many = $this->queryCount($url);

            $this->assertSame($few, $many, 'Queries must not grow with the number of parts on '.$url);
        }
    }

    public function testAnonymousWithoutPermissionGets403NotLogin(): void
    {
        $this->setAnonymousPermission('parts', 'read', false);
        $this->setAnonymousPermission('categories', 'read', false);

        foreach (['/pt_BR/quiosque', '/pt_BR/quiosque/peca/'.$this->resistor->getID(), '/pt_BR/quiosque/busca?q=4k7',
                     '/pt_BR/quiosque/categoria/'.$this->category->getID()] as $url) {
            $crawler = $this->client->request('GET', $url);

            $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $url);
            $this->assertCount(1, $crawler->filter('body.kiosk [data-kiosk-denied]'), $url);
            $this->assertCount(0, $crawler->filter('a[href*="login"]'), $url);
        }

        $lot = $this->resistor->getPartLots()->first();
        $this->client->request('POST', '/pt_BR/quiosque/peca/'.$this->resistor->getID().'/acender/'.$lot->getID(), ['_token' => 'x']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame(['dispatched' => 0], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testPartPageAfterWithdrawDoesNotLightTheDrawersAgain(): void
    {
        $this->client->request('GET', '/pt_BR/quiosque/peca/'.$this->resistor->getID().'?ok=1');

        $this->assertResponseIsSuccessful();
        $sent = self::getContainer()->get('messenger.transport.async')->getSent();
        $messages = array_filter($sent, static fn ($env) => $env->getMessage() instanceof WledHighlightMessage);
        $this->assertCount(0, $messages);
    }

    public function testPrivateOrExternalOnlyPictureShowsPlaceholder(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $type = (new AttachmentType())->setName('Quiosque fotos');
        $em->persist($type);

        foreach (['secure' => ['%SECURE%/foto.png', null], 'external' => [null, 'https://example.com/foto.png']] as $case => [$internal, $external]) {
            $picture = (new PartAttachment())->setName('Foto '.$case)->setAttachmentType($type);
            $picture->setInternalPath($internal);
            $picture->setExternalPath($external);
            $this->bare->addAttachment($picture);
            $this->bare->setMasterPictureAttachment($picture);
            $em->flush();

            $crawler = $this->client->request('GET', '/pt_BR/quiosque/peca/'.$this->bare->getID());

            $this->assertResponseIsSuccessful();
            $this->assertStringContainsString('part_placeholder', (string) $crawler->filter('img.kiosk-part-image')->attr('src'), $case);
        }
    }
}
