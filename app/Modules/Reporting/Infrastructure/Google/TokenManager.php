<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Reporting\Models\IntegrationConnection;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Menyediakan access token yang masih berlaku dan menyegarkannya dengan refresh token.
 *
 * Penanganan galat penyegaran (didokumentasikan):
 *  - 400 `invalid_grant` : refresh token dicabut/kedaluwarsa → koneksi ditandai dicabut, pengguna harus menghubungkan ulang.
 *  - 429 / 5xx / jaringan: sementara → galat transien (koneksi TETAP), pemanggil boleh mencoba lagi nanti.
 *  - galat lain          : konfigurasi (mis. invalid_client) → galat tanpa mencabut koneksi pengguna.
 */
final class TokenManager
{
    public function __construct(
        private readonly GoogleCredentials $credentials,
        private readonly ConnectionStore $store,
        private readonly Auditor $auditor,
    ) {}

    /** @throws GoogleApiException */
    public function accessToken(string $userId, bool $forceRefresh = false): string
    {
        $connection = $this->store->active($userId)
            ?? throw new GoogleApiException('Akun Google belum terhubung.', 0, true);

        if (! $forceRefresh && $connection->access_token !== null && ! $connection->isExpiringSoon()) {
            return $connection->access_token;
        }

        return $this->refresh($connection, $forceRefresh);
    }

    public function markRevoked(IntegrationConnection $connection, string $reason): void
    {
        $connection->forceFill(['revoked_at' => now(), 'access_token' => null, 'refresh_token' => null])->save();
        $this->auditor->record('integration.revoked', null, 'integration_connection', $connection->id, ['provider' => 'google', 'reason' => $reason], $connection->user_id);
    }

    private function refresh(IntegrationConnection $connection, bool $force): string
    {
        try {
            return Cache::lock('google-token-refresh:'.$connection->id, 15)->block(5, fn () => $this->doRefresh($connection, $force));
        } catch (LockTimeoutException $e) {
            throw new GoogleApiException('Penyegaran token Google sedang berlangsung. Coba lagi sebentar.', 0, false, $e);
        }
    }

    private function doRefresh(IntegrationConnection $connection, bool $force): string
    {
        $connection->refresh(); // proses lain mungkin sudah menyegarkan
        if ($connection->revoked_at !== null) {
            throw new GoogleApiException('Koneksi Google telah diputus. Hubungkan ulang.', 0, true);
        }
        if (! $force && $connection->access_token !== null && ! $connection->isExpiringSoon()) {
            return $connection->access_token;
        }
        if ($connection->refresh_token === null) {
            $this->markRevoked($connection, 'no_refresh_token');
            throw new GoogleApiException('Koneksi Google berakhir. Hubungkan ulang.', 0, true);
        }

        try {
            $response = Http::asForm()->timeout(10)->connectTimeout(5)->post(GoogleCredentials::TOKEN_URL, [
                'client_id' => $this->credentials->clientId(),
                'client_secret' => $this->credentials->clientSecret(),
                'refresh_token' => $connection->refresh_token,
                'grant_type' => 'refresh_token',
            ]);
        } catch (ConnectionException $e) {
            throw new GoogleApiException('Tidak dapat menghubungi Google untuk menyegarkan akses.', 0, false, $e);
        }

        if ($response->status() === 400 && $response->json('error') === 'invalid_grant') {
            $this->markRevoked($connection, 'invalid_grant');
            throw new GoogleApiException('Akses Google dicabut atau kedaluwarsa. Hubungkan ulang.', 400, true);
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new GoogleApiException('Layanan Google sementara tidak tersedia. Coba lagi nanti.', $response->status());
        }
        $accessToken = $response->json('access_token');
        if (! $response->successful() || ! is_string($accessToken) || $accessToken === '') {
            throw new GoogleApiException('Gagal menyegarkan akses Google.', $response->status());
        }

        $attributes = [
            'access_token' => $accessToken,
            'expires_at' => now()->addSeconds((int) ($response->json('expires_in') ?: 3600)),
        ];
        if (is_string($response->json('refresh_token')) && $response->json('refresh_token') !== '') {
            $attributes['refresh_token'] = $response->json('refresh_token');
        }
        if (is_string($response->json('scope')) && $response->json('scope') !== '') {
            $attributes['scopes'] = array_values(array_filter(explode(' ', (string) $response->json('scope'))));
        }
        $connection->forceFill($attributes)->save();

        return $accessToken;
    }
}
