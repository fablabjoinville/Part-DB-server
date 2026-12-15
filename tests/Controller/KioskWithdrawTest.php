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

use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\UserSystem\User;
use App\Message\WledHighlightMessage;
use App\Services\UserSystem\PermissionManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;

#[Group('slow')]
#[Group('DB')]
final class KioskWithdrawTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Part $part;
    private int $lotId;
    private int $otherLotId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $category = (new Category())->setName('Quiosque Retirada');
        $this->em->persist($category);
        $location = (new StorageLocation())->setName('E40');
        $this->em->persist($location);

        $this->part = (new Part())->setName('Capacitor 100 nF')->setCategory($category);
        $lot = (new PartLot())->setStorageLocation($location)->setAmount(10);
        $this->part->addPartLot($lot);
        $this->em->persist($this->part);

        $other = (new Part())->setName('Outra peça')->setCategory($category);
        $otherLot = (new PartLot())->setStorageLocation($location)->setAmount(50);
        $other->addPartLot($otherLot);
        $this->em->persist($other);

        $this->em->flush();
        $this->lotId = $lot->getID();
        $this->otherLotId = $otherLot->getID();
    }

    private function grantKioskPermissions(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('partdb:kiosk:setup-permissions'));
        $tester->execute([]);
    }

    private function partUrl(): string
    {
        return '/pt_BR/quiosque/peca/'.$this->part->getID();
    }

    private function withdrawToken(): string
    {
        $crawler = $this->client->request('GET', $this->partUrl());
        $this->assertResponseIsSuccessful();
        $input = $crawler->filter('form.kiosk-withdraw input[name="_token"]');
        $this->assertCount(1, $input, 'The withdraw form must be rendered');

        return (string) $input->attr('value');
    }

    private function postWithdraw(array $fields): void
    {
        $this->client->request('POST', $this->partUrl().'/retirar', $fields);
    }

    private function lotAmount(int $lotId): float
    {
        $this->em->clear();

        return $this->em->find(PartLot::class, $lotId)->getAmount();
    }

    public function testWithdrawReducesStockAndLogs(): void
    {
        $this->grantKioskPermissions();
        $token = $this->withdrawToken();

        $this->postWithdraw(['lot' => $this->lotId, 'amount' => '3', '_token' => $token]);

        $this->assertResponseRedirects($this->partUrl().'?ok=1');
        $this->assertSame(7.0, $this->lotAmount($this->lotId));

        $entries = array_filter(
            $this->em->getRepository(PartStockChangedLogEntry::class)->findAll(),
            fn (PartStockChangedLogEntry $e): bool => $e->getTargetID() === $this->lotId,
        );
        $this->assertCount(1, $entries);
        $entry = array_values($entries)[0];
        $this->assertSame('Retirada no quiosque', $entry->getComment());
        $this->assertSame(10.0, $entry->getOldStock());
        $this->assertSame(7.0, $entry->getNewStock());

        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('[data-kiosk-withdraw-success]'));
        $this->assertCount(1, $crawler->filter('body[data-kiosk--idle-timeout-value="5000"]'));
    }

    public function testWithdrawRejectsInvalidAmounts(): void
    {
        $this->grantKioskPermissions();
        $token = $this->withdrawToken();

        $cases = [
            ['lot' => $this->lotId, 'amount' => '0'],
            ['lot' => $this->lotId, 'amount' => '-1'],
            ['lot' => $this->lotId, 'amount' => '11'],
            ['lot' => $this->lotId, 'amount' => '1.5'],
            ['lot' => $this->lotId, 'amount' => 'abc'],
            ['lot' => $this->otherLotId, 'amount' => '1'],
            ['lot' => '999999', 'amount' => '1'],
        ];

        foreach ($cases as $fields) {
            $this->postWithdraw($fields + ['_token' => $token]);
            $this->assertResponseRedirects($this->partUrl(), null, 'Case: '.json_encode($fields));
            $this->assertSame(10.0, $this->lotAmount($this->lotId), 'Case: '.json_encode($fields));
            $this->assertSame(50.0, $this->lotAmount($this->otherLotId), 'Case: '.json_encode($fields));

            $crawler = $this->client->followRedirect();
            $this->assertCount(1, $crawler->filter('[data-kiosk-withdraw-error]'), 'Case: '.json_encode($fields));
        }
    }

    public function testWithdrawRequiresCsrf(): void
    {
        $this->grantKioskPermissions();
        $token = $this->withdrawToken();

        $this->postWithdraw(['lot' => $this->lotId, 'amount' => '1', '_token' => 'invalid']);
        $this->assertResponseRedirects($this->partUrl());
        $this->assertSame(10.0, $this->lotAmount($this->lotId));

        $this->postWithdraw(['lot' => $this->lotId, 'amount' => '1', '_token' => $token]);
        $this->assertResponseRedirects($this->partUrl().'?ok=1');
        $this->assertSame(9.0, $this->lotAmount($this->lotId));

        // A double tap sends the same POST again: the used token must not work twice
        $this->postWithdraw(['lot' => $this->lotId, 'amount' => '1', '_token' => $token]);
        $this->assertResponseRedirects($this->partUrl());
        $this->assertSame(9.0, $this->lotAmount($this->lotId));
    }

    public function testWithdrawForbiddenWithoutPermission(): void
    {
        $this->postWithdraw(['lot' => $this->lotId, 'amount' => '1', '_token' => 'whatever']);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame(10.0, $this->lotAmount($this->lotId));
    }

    public function testNoFormWhenStockUnknown(): void
    {
        $this->grantKioskPermissions();
        $lot = $this->em->find(PartLot::class, $this->lotId);
        $lot->setInstockUnknown(true);
        $this->em->flush();

        $crawler = $this->client->request('GET', $this->partUrl());

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('form.kiosk-withdraw'));
        $this->assertCount(0, $crawler->filter('[data-kiosk-withdraw-submit]'));
    }

    public function testSingleLotIsHiddenField(): void
    {
        $this->grantKioskPermissions();
        $crawler = $this->client->request('GET', $this->partUrl());

        $this->assertResponseIsSuccessful();
        $lot = $crawler->filter('form.kiosk-withdraw input[type="hidden"][name="lot"]');
        $this->assertCount(1, $lot);
        $this->assertSame((string) $this->lotId, $lot->attr('value'));
        $this->assertCount(1, $crawler->filter('form.kiosk-withdraw [data-kiosk-withdraw-submit]'));
    }

    public function testSeveralLotsShowOneButtonPerLocation(): void
    {
        $this->grantKioskPermissions();
        $part = $this->em->find(Part::class, $this->part->getID());
        $second = (new StorageLocation())->setName('E41');
        $this->em->persist($second);
        $part->addPartLot((new PartLot())->setStorageLocation($second)->setAmount(4));
        $this->em->flush();

        $crawler = $this->client->request('GET', $this->partUrl());

        $this->assertResponseIsSuccessful();
        $choices = $crawler->filter('form.kiosk-withdraw input[type="radio"][name="lot"]');
        $this->assertCount(2, $choices);
        $this->assertStringContainsString('E40', $crawler->filter('form.kiosk-withdraw')->text());
        $this->assertStringContainsString('E41', $crawler->filter('form.kiosk-withdraw')->text());
    }

    public function testReadOnlyAnonymousGetsNoFormAnd403OnWithdraw(): void
    {
        $this->grantKioskPermissions();
        $anonymous = $this->em->find(User::class, User::ID_ANONYMOUS);
        self::getContainer()->get(PermissionManager::class)->setPermission($anonymous, 'parts_stock', 'withdraw', false);
        $this->em->flush();

        $crawler = $this->client->request('GET', $this->partUrl());
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('form.kiosk-withdraw'));

        $this->postWithdraw(['lot' => $this->lotId, 'amount' => '1', '_token' => 'whatever']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame(10.0, $this->lotAmount($this->lotId));
    }

    public function testFailedWithdrawDoesNotLightTheDrawersAgain(): void
    {
        $this->grantKioskPermissions();
        $this->withdrawToken();
        $transport = self::getContainer()->get('messenger.transport.async');
        $transport->reset();

        $this->postWithdraw(['lot' => $this->lotId, 'amount' => '0', '_token' => 'invalid']);
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();

        $messages = array_filter($transport->getSent(), static fn ($env) => $env->getMessage() instanceof WledHighlightMessage);
        $this->assertCount(0, $messages);
    }
}
