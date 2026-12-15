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

namespace App\Tests\Command\Kiosk;

use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('DB')]
final class SetupKioskPermissionsCommandTest extends KernelTestCase
{
    private function runCommand(): CommandTester
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('partdb:kiosk:setup-permissions'));
        $tester->execute([]);

        return $tester;
    }

    public function testGrantsKioskPermissionsAndIsIdempotent(): void
    {
        self::bootKernel();

        $first = $this->runCommand();
        $this->assertSame(Command::SUCCESS, $first->getStatusCode());

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $anon = $em->find(User::class, User::ID_ANONYMOUS);
        $permissions = self::getContainer()->get(PermissionManager::class);

        $this->assertTrue($permissions->inherit($anon, 'parts_stock', 'withdraw'));
        $this->assertTrue($permissions->inherit($anon, 'parts', 'read'));
        $this->assertFalse($permissions->inherit($anon, 'parts', 'edit'));
        $this->assertFalse($permissions->inherit($anon, 'parts_stock', 'add'));
        $this->assertFalse($permissions->inherit($anon, 'attachments', 'show_private'));

        $second = $this->runCommand();
        $this->assertSame(Command::SUCCESS, $second->getStatusCode());
        $this->assertStringContainsString('Nothing to change', $second->getDisplay());
    }
}
