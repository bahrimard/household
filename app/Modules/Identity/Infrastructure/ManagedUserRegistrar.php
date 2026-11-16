<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure;

use App\Modules\Identity\Application\RegisterUser;
use App\Modules\Identity\Contracts\UserRegistrar;
use App\Modules\Identity\Data\UserView;

final class ManagedUserRegistrar implements UserRegistrar
{
    public function __construct(private readonly RegisterUser $register) {}

    public function registerManaged(string $name, string $email, string $password, string $guardianUserId): UserView
    {
        $user = ($this->register)($name, $email, $password, managedByUserId: $guardianUserId, emailVerified: true);

        return new UserView($user->id, $user->name, $user->email, $user->locale, $user->timezone, $user->status);
    }
}
