<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Media\Domain\ByteRange;
use App\Modules\Media\Domain\JpegExifStripper;
use App\Modules\Media\Domain\MediaTypePolicy;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Menyajikan isi berkas. Dipanggil hanya SETELAH controller memeriksa otorisasi dan mencatat file_access_logs.
 * Mendukung HTTP Range (video/audio dapat di-seek). JPEG yang dilihat selain pemilik dibersihkan dari EXIF/GPS.
 */
final class MediaStreamer
{
    private const CHUNK = 65536;

    public function __construct(private readonly MediaDisk $disks) {}

    public function respond(Request $request, MediaAsset $asset, bool $download, bool $stripExif): Response
    {
        $disk = $this->disks->forAsset($asset);
        $mime = MediaTypePolicy::isInlineSafe($asset->mime) || $download ? $asset->mime : 'application/octet-stream';
        $inline = ! $download && MediaTypePolicy::isInlineSafe($asset->mime);
        $headers = $this->headers($asset, $mime, $inline);

        if ($stripExif && $asset->mime === 'image/jpeg') {
            $bytes = JpegExifStripper::strip((string) $disk->get($asset->path));

            return new Response($bytes, 200, $headers + ['Content-Length' => (string) strlen($bytes)]);
        }

        $size = $asset->size;
        $range = ByteRange::parse($request->header('Range'), $size);
        if ($range === false) {
            return new Response('', 416, ['Content-Range' => "bytes */{$size}"] + $headers);
        }

        $start = $range === null ? 0 : $range->start;
        $length = $range === null ? $size : $range->length();
        $status = $range === null ? 200 : 206;
        $headers['Content-Length'] = (string) $length;
        if ($range !== null) {
            $headers['Content-Range'] = "bytes {$range->start}-{$range->end}/{$size}";
        }

        return new StreamedResponse(function () use ($disk, $asset, $start, $length) {
            $stream = $disk->readStream($asset->path);
            if (! is_resource($stream)) {
                return;
            }
            if ($start > 0 && @fseek($stream, $start) !== 0) {
                // aliran tidak dapat di-seek (mis. objek S3): buang byte awal
                $skipped = 0;
                while ($skipped < $start && ! feof($stream)) {
                    $skipped += strlen((string) fread($stream, min(self::CHUNK, $start - $skipped)));
                }
            }
            $remaining = $length;
            while ($remaining > 0 && ! feof($stream)) {
                $chunk = fread($stream, min(self::CHUNK, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
                if (connection_aborted()) {
                    break;
                }
            }
            fclose($stream);
        }, $status, $headers);
    }

    /** Thumbnail JPEG (selalu inline). */
    public function thumbnail(MediaAsset $asset): Response
    {
        $bytes = (string) $this->disks->forAsset($asset)->get((string) $asset->thumb_path);

        return new Response($bytes, 200, [
            'Content-Type' => 'image/jpeg', 'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string, string> */
    private function headers(MediaAsset $asset, string $mime, bool $inline): array
    {
        return [
            'Content-Type' => $mime,
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $this->fallbackName($asset->original_name), $this->asciiName($asset->original_name)),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, no-store',
        ];
    }

    private function fallbackName(string $name): string
    {
        return $name;
    }

    private function asciiName(string $name): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? 'berkas';

        return str_replace(['%', '/', '\\'], '_', $ascii);
    }
}
