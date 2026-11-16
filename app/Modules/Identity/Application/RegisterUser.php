<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Events\UserRegistered;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserProfile;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;

final class RegisterUser
{
    public function __construct(private readonly Auditor $auditor) {}

    public function __invoke(
        string $name,
        string $email,
        ?string $password,
        string $locale = 'id',
        string $timezone = 'Asia/Jakarta',
        ?string $managedByUserId = null,
        bool $emailVerified = false,
    ): User {
        $user = DB::transaction(function () use ($name, $email, $password, $locale, $timezone, $managedByUserId, $emailVerified) {
            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'locale' => $locale,
                'timezone' => $timezone,
                'managed_by_user_id' => $managedByUserId,
                'email_verified_at' => $emailVerified ? now() : null,
            ]);
            UserProfile::query()->create(['user_id' => $user->id, 'display_name' => $name]);
            $user->refresh(); // muat nilai default dari database (mis. status)

            // Modul Family membuat person + tautan (Family mendengarkan event ini).
            event(new UserRegistered($user->id, $name, $user->email, $managedByUserId));
            $this->auditor->record('user.registered', null, 'user', $user->id, [], $user->id);

            return $user;
        });

        if (! $emailVerified) {
            event(new Registered($user)); // memicu email verifikasi
        }

        return $user;
    }
}
