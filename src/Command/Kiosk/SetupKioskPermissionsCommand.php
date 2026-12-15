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

namespace App\Command\Kiosk;

use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Gives the anonymous user what the touch kiosk needs: read access to parts, categories, storage locations,
 * footprints and the attachment list (plus the read permissions these imply), and stock withdrawal. It also sets
 * to "deny" the operations listed in PERMISSIONS (creating/editing/deleting parts, editing categories and storage
 * locations, adding/moving stock, showing private attachments). Every other permission of the anonymous user is
 * left as it was, so this is not a general "deny all editing". Safe to run repeatedly.
 */
#[AsCommand('partdb:kiosk:setup-permissions', 'Configures the permissions of the anonymous user for the touch kiosk')]
final class SetupKioskPermissionsCommand extends Command
{
    /** permission => operation => value */
    private const PERMISSIONS = [
        'parts' => ['read' => true, 'create' => false, 'edit' => false, 'delete' => false],
        'categories' => ['read' => true, 'edit' => false],
        'storelocations' => ['read' => true, 'edit' => false],
        'footprints' => ['read' => true],
        'attachments' => ['list_attachments' => true, 'show_private' => false],
        'parts_stock' => ['withdraw' => true, 'add' => false, 'move' => false],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PermissionManager $permissionManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $anonymous = $this->em->find(User::class, User::ID_ANONYMOUS);
        if (!$anonymous instanceof User) {
            $io->error('The anonymous user (ID '.User::ID_ANONYMOUS.') does not exist.');

            return Command::FAILURE;
        }

        $before = $this->snapshot($anonymous);

        foreach (self::PERMISSIONS as $permission => $operations) {
            foreach ($operations as $operation => $value) {
                $this->permissionManager->setPermission($anonymous, $permission, $operation, $value);
            }
        }
        // Grants implied by the ones above (e.g. parts.read => suppliers.read) must be set too
        $this->permissionManager->ensureCorrectSetOperations($anonymous);
        // ...but a denial always wins, even if another grant of the user implies the operation
        foreach (self::PERMISSIONS as $permission => $operations) {
            foreach ($operations as $operation => $value) {
                if ($value === false && $this->permissionManager->dontInherit($anonymous, $permission, $operation) !== false) {
                    $io->warning(sprintf('%s.%s was implied by another permission of the anonymous user; forcing it to deny.', $permission, $operation));
                    $this->permissionManager->setPermission($anonymous, $permission, $operation, false);
                }
            }
        }

        $changes = [];
        foreach ($this->snapshot($anonymous) as $key => $value) {
            if ($before[$key] !== $value) {
                $changes[] = [$key, $this->format($before[$key]), $this->format($value)];
            }
        }

        if ($changes === []) {
            $io->success('Nothing to change: the anonymous user is already configured for the kiosk.');

            return Command::SUCCESS;
        }

        $this->em->flush();

        $io->table(['Permission', 'Before', 'After'], $changes);
        $io->success(sprintf('Changed %d permission(s) of the anonymous user.', count($changes)));

        return Command::SUCCESS;
    }

    /**
     * @return array<string, bool|null> "permission.operation" => value set directly on the user
     */
    private function snapshot(User $user): array
    {
        $result = [];
        foreach (array_keys($this->permissionManager->getPermissionStructure()['perms']) as $permission) {
            foreach ($this->permissionManager->listOperationsForPermission($permission) as $operation) {
                $result[$permission.'.'.$operation] = $this->permissionManager->dontInherit($user, $permission, $operation);
            }
        }

        return $result;
    }

    private function format(?bool $value): string
    {
        return match ($value) {
            true => 'allow',
            false => 'deny',
            null => 'inherit',
        };
    }
}
