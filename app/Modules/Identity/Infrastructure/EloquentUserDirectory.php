<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure;

use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Identity\Data\UserView;
use App\Modules\Identity\Models\User;

final class EloquentUserDirectory implements UserDirectory
{
    public function find(string $userId): ?UserView
    {
        $user = User::query()->find($userId);

        return $user === null ? null : $this->view($user);
    }

    public function findMany(array $userIds): array
    {
        $out = [];
        foreach (User::query()->whereIn('id', $userIds)->get() as $user) {
            $out[$user->id] = $this->view($user);
        }

        return $out;
    }

    public function findByEmail(string $email): ?UserView
    {
        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();

        return $user === null ? null : $this->view($user);
    }

    public function isActive(string $userId): bool
    {
        // Status dibaca langsung agar suspensi berlaku segera, tanpa memo lintas pemanggilan.
        return User::query()->whereKey($userId)->where('status', 'active')->exists();
    }

    public function managerOf(string $userId): ?string
    {
        $id = User::query()->whereKey($userId)->value('managed_by_user_id');

        return $id === null ? null : (string) $id;
    }

    private function view(User $user): UserView
    {
        return new UserView($user->id, $user->name, $user->email, $user->locale, $user->timezone, $user->status);
    }
}
