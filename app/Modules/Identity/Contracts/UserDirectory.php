<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Data\UserView;

interface UserDirectory
{
    public function find(string $userId): ?UserView;

    /** @param  list<string>  $userIds
     * @return array<string, UserView> dikunci dengan user id */
    public function findMany(array $userIds): array;

    public function findByEmail(string $email): ?UserView;

    public function isActive(string $userId): bool;

    /** User id pengelola (wali) akun anak yang dikelola, atau null. */
    public function managerOf(string $userId): ?string;
}
