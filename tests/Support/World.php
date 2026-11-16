<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Family\Application\HouseholdService;
use App\Modules\Family\Application\MemberService;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Application\RegisterUser;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Str;

/** Pembantu tes untuk membangun skenario (user, rumah tangga, anggota) lewat layanan aplikasi sungguhan. */
final class World
{
    public static function user(string $name = 'Budi Santoso', ?string $email = null, string $password = 'Rahasia-Aman-123'): User
    {
        $email ??= Str::slug($name).'-'.Str::random(6).'@example.test';

        return app(RegisterUser::class)($name, $email, $password, emailVerified: true);
    }

    /** @param  array<string, mixed>  $attrs */
    public static function household(User $owner, array $attrs = []): Household
    {
        return app(HouseholdService::class)->create($owner->id, $attrs + ['name' => 'Keluarga Contoh', 'base_currency' => 'IDR', 'country_code' => 'ID', 'timezone' => 'Asia/Jakarta']);
    }

    /** Tambah user baru sebagai anggota rumah tangga dengan peran tertentu. */
    public static function member(Household $household, User $actor, string $role = 'member', ?string $name = null): User
    {
        $user = self::user($name ?? ucfirst($role).' '.Str::random(4));
        $personId = (string) \DB::table('person_user_links')->where('user_id', $user->id)->value('person_id');
        app(MemberService::class)->add($household->id, $personId, $role, $actor->id);

        return $user;
    }

    public static function personId(User $user): string
    {
        return (string) \DB::table('person_user_links')->where('user_id', $user->id)->value('person_id');
    }
}
