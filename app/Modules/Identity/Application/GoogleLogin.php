<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/** Login Google lewat OAuth 2.0 authorization-code (API resmi Google). Nonaktif bila client id kosong. */
final class GoogleLogin
{
    public function __construct(private readonly RegisterUser $register) {}

    public function enabled(): bool
    {
        return (string) config('services.google.client_id') !== '' && (string) config('services.google.client_secret') !== '';
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'prompt' => 'select_account',
        ]);
    }

    public function redirectUri(): string
    {
        return (string) (config('services.google.redirect') ?: url('/auth/google/callback'));
    }

    public function userFromCode(string $code): User
    {
        $token = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ]);
        if (! $token->successful() || ! $token->json('access_token')) {
            throw new RuntimeException('Gagal menukar kode otorisasi Google.');
        }

        $info = Http::withToken((string) $token->json('access_token'))->timeout(10)
            ->get('https://openidconnect.googleapis.com/v1/userinfo');
        if (! $info->successful() || ! $info->json('sub') || ! $info->json('email')) {
            throw new RuntimeException('Gagal membaca profil Google.');
        }
        // Menautkan ke akun yang ada berdasarkan email hanya aman bila Google memverifikasi email tersebut.
        if ($info->json('email_verified') !== true) {
            throw new RuntimeException('Email Google belum terverifikasi.');
        }

        $sub = (string) $info->json('sub');
        $email = mb_strtolower((string) $info->json('email'));

        $userId = DB::table('oauth_identities')->where('provider', 'google')->where('provider_user_id', $sub)->value('user_id');
        $user = $userId ? User::query()->find($userId) : User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($user === null) {
            $user = ($this->register)((string) ($info->json('name') ?: $email), $email, null, emailVerified: true);
        }
        if ($user->status !== 'active') {
            throw new RuntimeException('Akun tidak aktif.');
        }

        DB::table('oauth_identities')->updateOrInsert(
            ['provider' => 'google', 'provider_user_id' => $sub],
            ['id' => (string) Str::uuid7(), 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()],
        );
        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }
}
