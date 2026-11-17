<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Klien HTTP tipis untuk API resmi Google dengan token pengguna.
 *
 * Kebijakan (didokumentasikan):
 *  - Timeout 15 dtk (koneksi 5 dtk); unggahan memakai `timeout` lebih panjang lewat opsi.
 *  - Maksimal 3 percobaan untuk jaringan putus, 429, dan 5xx, dengan backoff eksponensial 200 ms (dan menghormati
 *    `Retry-After` hingga 5 dtk untuk 429).
 *  - 401: token disegarkan SEKALI lalu diulang; tetap 401 → koneksi ditandai dicabut dan pengguna diminta menghubungkan ulang.
 *  - 403: izin/kuota tidak mencukupi → galat tanpa percobaan ulang. 4xx lain → galat, kecuali status diizinkan lewat `$allow`.
 *  - Pesan galat tidak pernah memuat token atau isi respons.
 */
final class GoogleApiClient
{
    public const MAX_ATTEMPTS = 3;

    public const BACKOFF_MS = 200;

    public function __construct(private readonly TokenManager $tokens, private readonly ConnectionStore $store) {}

    /**
     * @param  array{query?: array<string, mixed>, json?: array<string, mixed>, body?: Closure|string, headers?: array<string, string>, timeout?: int}  $options
     * @param  list<int>  $allow  status 4xx yang dikembalikan ke pemanggil (mis. 404 pada penghapusan)
     *
     * @throws GoogleApiException
     */
    public function request(string $userId, string $method, string $url, array $options = [], array $allow = []): Response
    {
        $attempt = 0;
        $refreshed = false;

        while (true) {
            $attempt++;
            $token = $this->tokens->accessToken($userId);

            try {
                $response = $this->send($token, $method, $url, $options);
            } catch (ConnectionException $e) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw new GoogleApiException('Tidak dapat menghubungi Google. Coba lagi nanti.', 0, false, $e);
                }
                $this->backoff($attempt);

                continue;
            }

            $status = $response->status();
            if ($response->successful() || in_array($status, $allow, true)) {
                return $response;
            }

            if ($status === 401) {
                if ($refreshed) {
                    $connection = $this->store->active($userId);
                    if ($connection !== null) {
                        $this->tokens->markRevoked($connection, 'unauthorized');
                    }
                    throw new GoogleApiException('Akses Google ditolak. Hubungkan ulang akun Google.', 401, true);
                }
                $this->tokens->accessToken($userId, forceRefresh: true);
                $refreshed = true;
                $attempt--; // penyegaran token bukan percobaan yang terbuang

                continue;
            }

            if ($status === 429 || $status >= 500) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw new GoogleApiException(
                        $status === 429 ? 'Batas permintaan Google tercapai. Coba lagi nanti.' : 'Layanan Google sedang bermasalah. Coba lagi nanti.',
                        $status,
                    );
                }
                $this->backoff($attempt, $status === 429 ? (int) $response->header('Retry-After') : 0);

                continue;
            }

            throw new GoogleApiException(
                $status === 403 ? 'Izin Google tidak mencukupi atau kuota habis.' : 'Permintaan ke Google ditolak.',
                $status,
            );
        }
    }

    /** @param  array<string, mixed>  $options */
    private function send(string $token, string $method, string $url, array $options): Response
    {
        $pending = Http::withToken($token)->acceptJson()
            ->timeout((int) ($options['timeout'] ?? 15))->connectTimeout(5);
        if (isset($options['headers'])) {
            $pending = $pending->withHeaders($options['headers']);
        }

        $guzzle = [];
        if (isset($options['query'])) {
            $guzzle['query'] = $options['query'];
        }
        if (isset($options['json'])) {
            $guzzle['json'] = $options['json'];
        }
        if (isset($options['body'])) {
            $guzzle['body'] = $options['body'] instanceof Closure ? ($options['body'])() : $options['body'];
        }

        return $pending->send(strtoupper($method), $url, $guzzle);
    }

    private function backoff(int $attempt, int $retryAfterSeconds = 0): void
    {
        $ms = self::BACKOFF_MS * (2 ** ($attempt - 1));
        if ($retryAfterSeconds > 0) {
            $ms = max($ms, min($retryAfterSeconds, 5) * 1000);
        }
        Sleep::for($ms)->milliseconds();
    }
}
