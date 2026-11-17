<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

use App\Modules\Reporting\Contracts\YouTubeGateway;
use App\Modules\Reporting\Data\UploadResult;
use GuzzleHttp\Psr7\Utils;

/**
 * Adapter nyata YouTube Data API v3: unggah resumable (inisiasi sesi, lalu PUT berkas) dan status pemrosesan.
 * Belum diverifikasi terhadap Google sungguhan.
 *
 * Keterbatasan: berkas dikirim dalam SATU permintaan PUT (tanpa potongan/resume per-byte). Bila percobaan ulang
 * terjadi, pengiriman diulang dari awal ke sesi yang sama. Untuk video sangat besar, pemanggil sebaiknya
 * menjalankan unggahan lewat job antrean berwaktu panjang dengan retry (lihat kontrak).
 */
final class HttpYouTubeGateway implements YouTubeGateway
{
    private const UPLOAD_URL = 'https://www.googleapis.com/upload/youtube/v3/videos';

    private const VIDEOS_URL = 'https://www.googleapis.com/youtube/v3/videos';

    private const PRIVACY = ['private', 'unlisted', 'public'];

    /** Batas waktu pengiriman berkas (detik). */
    private const UPLOAD_TIMEOUT = 900;

    public function __construct(private readonly GoogleApiClient $api, private readonly ConnectionStore $store) {}

    public function isConnected(string $userId): bool
    {
        return $this->store->hasScope($userId, GoogleCredentials::SCOPE_YOUTUBE_UPLOAD);
    }

    public function upload(string $userId, string $localPath, string $title, string $description, string $privacy = 'private'): UploadResult
    {
        if (! in_array($privacy, self::PRIVACY, true)) {
            throw new GoogleApiException('Privasi video tidak valid.');
        }
        $size = is_file($localPath) && is_readable($localPath) ? filesize($localPath) : false;
        if ($size === false || $size <= 0) {
            throw new GoogleApiException('Berkas video tidak ditemukan atau kosong.');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($localPath);
        if (! str_starts_with($mime, 'video/') && $mime !== 'application/octet-stream') {
            throw new GoogleApiException('Berkas bukan video yang didukung.');
        }

        $init = $this->api->request($userId, 'POST', self::UPLOAD_URL, [
            'query' => ['uploadType' => 'resumable', 'part' => 'snippet,status'],
            'json' => [
                'snippet' => ['title' => mb_substr($title, 0, 100), 'description' => mb_substr($description, 0, 5000)],
                'status' => ['privacyStatus' => $privacy, 'selfDeclaredMadeForKids' => false],
            ],
            'headers' => ['X-Upload-Content-Length' => (string) $size, 'X-Upload-Content-Type' => $mime],
        ]);

        $sessionUri = $init->header('Location');
        if ($sessionUri === '' || ! str_starts_with($sessionUri, 'https://')) {
            throw new GoogleApiException('Google tidak memberikan sesi unggah.', $init->status());
        }

        $response = $this->api->request($userId, 'PUT', $sessionUri, [
            'headers' => ['Content-Type' => $mime, 'Content-Length' => (string) $size],
            'body' => fn () => Utils::streamFor(fopen($localPath, 'rb')),
            'timeout' => self::UPLOAD_TIMEOUT,
        ]);

        $id = $response->json('id');
        if (! is_string($id) || $id === '') {
            throw new GoogleApiException('Respons YouTube tidak berisi id video.', $response->status());
        }

        return new UploadResult($id, 'https://www.youtube.com/watch?v='.$id, 'processing');
    }

    public function status(string $userId, string $externalId): string
    {
        $response = $this->api->request($userId, 'GET', self::VIDEOS_URL, ['query' => ['part' => 'status,processingDetails', 'id' => $externalId]]);
        $item = $response->json('items.0');
        if (! is_array($item)) {
            return 'failed'; // video tidak ditemukan/dihapus
        }

        $upload = (string) ($item['status']['uploadStatus'] ?? '');
        $processing = (string) ($item['processingDetails']['processingStatus'] ?? '');

        return match (true) {
            in_array($upload, ['failed', 'rejected', 'deleted'], true) || $processing === 'failed' => 'failed',
            $upload === 'processed' || $processing === 'succeeded' => 'ready',
            default => 'processing',
        };
    }
}
