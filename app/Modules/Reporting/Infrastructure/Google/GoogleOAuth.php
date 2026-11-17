<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Reporting\Models\IntegrationConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Alur OAuth 2.0 authorization-code manual (tanpa Socialite) untuk menghubungkan Calendar + YouTube.
 * Perlindungan: `state` acak sekali pakai terikat ke sesi dan pengguna (anti-CSRF), PKCE (S256),
 * `access_type=offline` + `prompt=consent` agar refresh token selalu diterbitkan.
 */
final class GoogleOAuth
{
    /** Batas umur sesi otorisasi (detik). */
    public const SESSION_TTL = 600;

    public function __construct(
        private readonly GoogleCredentials $credentials,
        private readonly ConnectionStore $store,
        private readonly TokenManager $tokens,
        private readonly Auditor $auditor,
    ) {}

    /** @return array{url: string, session: array<string, mixed>} `session` disimpan di sesi HTTP oleh controller */
    public function start(string $userId): array
    {
        if (! $this->credentials->configured()) {
            throw new GoogleApiException('Kredensial Google belum dikonfigurasi.', 0);
        }

        $state = Str::random(40);
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $url = GoogleCredentials::AUTH_URL.'?'.http_build_query([
            'client_id' => $this->credentials->clientId(),
            'redirect_uri' => $this->credentials->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', GoogleCredentials::scopes()),
            'state' => $state,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        return ['url' => $url, 'session' => ['state' => $state, 'verifier' => $verifier, 'user_id' => $userId, 'at' => time()]];
    }

    /**
     * @param  mixed  $session  nilai yang disimpan `start()` (sekali pakai: controller menghapusnya dari sesi)
     *
     * @throws GoogleApiException state/sesi tidak valid atau penukaran kode gagal
     */
    public function finish(string $userId, mixed $session, ?string $stateParam, ?string $code): IntegrationConnection
    {
        if (! is_array($session) || ! isset($session['state'], $session['verifier'], $session['user_id'], $session['at'])
            || ! is_string($stateParam) || $stateParam === '' || ! hash_equals((string) $session['state'], $stateParam)
            || $session['user_id'] !== $userId || (time() - (int) $session['at']) > self::SESSION_TTL) {
            throw new GoogleApiException('Sesi otorisasi Google tidak valid atau sudah kedaluwarsa. Coba lagi.', 403);
        }
        if ($code === null || $code === '') {
            throw new GoogleApiException('Otorisasi Google dibatalkan.', 400);
        }

        try {
            $response = Http::asForm()->timeout(10)->connectTimeout(5)->post(GoogleCredentials::TOKEN_URL, [
                'code' => $code,
                'client_id' => $this->credentials->clientId(),
                'client_secret' => $this->credentials->clientSecret(),
                'redirect_uri' => $this->credentials->redirectUri(),
                'grant_type' => 'authorization_code',
                'code_verifier' => $session['verifier'],
            ]);
        } catch (ConnectionException $e) {
            throw new GoogleApiException('Tidak dapat menghubungi Google. Coba lagi nanti.', 0, false, $e);
        }

        $accessToken = $response->json('access_token');
        if (! $response->successful() || ! is_string($accessToken) || $accessToken === '') {
            throw new GoogleApiException('Gagal menukar kode otorisasi Google.', $response->status());
        }

        $scopes = array_values(array_filter(explode(' ', (string) $response->json('scope', ''))));

        return DB::transaction(function () use ($userId, $response, $accessToken, $scopes) {
            $previous = $this->store->active($userId);
            $refreshToken = is_string($response->json('refresh_token')) ? $response->json('refresh_token') : $previous?->refresh_token;
            $previous?->forceFill(['revoked_at' => now(), 'access_token' => null, 'refresh_token' => null])->save();

            /** @var IntegrationConnection $connection */
            $connection = IntegrationConnection::query()->create([
                'user_id' => $userId,
                'provider' => 'google',
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'scopes' => $scopes,
                'expires_at' => now()->addSeconds((int) ($response->json('expires_in') ?: 3600)),
            ]);
            $this->auditor->record('integration.connected', null, 'integration_connection', $connection->id, ['provider' => 'google', 'scopes' => $scopes], $userId);

            return $connection;
        });
    }

    /** Memutus koneksi: token dicabut di Google (upaya terbaik) lalu dihapus lokal. */
    public function disconnect(string $userId): bool
    {
        $connection = $this->store->active($userId);
        if ($connection === null) {
            return false;
        }

        $this->revokeRemote($connection->refresh_token ?? $connection->access_token);
        $this->tokens->markRevoked($connection, 'user_disconnected');

        return true;
    }

    /** Pencabutan di sisi Google tidak boleh menggagalkan pemutusan lokal. */
    public function revokeRemote(?string $token): void
    {
        if ($token === null || $token === '') {
            return;
        }
        try {
            Http::asForm()->timeout(5)->connectTimeout(3)->post(GoogleCredentials::REVOKE_URL, ['token' => $token]);
        } catch (Throwable) {
            // diabaikan: token lokal tetap dihapus
        }
    }
}
