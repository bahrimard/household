<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\StorageProvider;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Pemilihan disk penyimpanan media. Disk bawaan: config('filesystems.media_disk') ?? config('media.disk') ?? disk bawaan Laravel.
 * Rumah tangga dapat memiliki penyedia default (S3-kompatibel) yang konfigurasinya terenkripsi di basis data.
 * Tidak ada URL publik: semua akses lewat controller yang memeriksa otorisasi.
 */
final class MediaDisk
{
    public function defaultName(): string
    {
        return (string) (config('filesystems.media_disk') ?? (config('media.disk') ?: config('filesystems.default')));
    }

    /** @return array{0: Filesystem, 1: string, 2: string|null} [disk, nama disk tercatat, id penyedia] */
    public function forUpload(string $householdId): array
    {
        $provider = StorageProvider::query()->where('household_id', $householdId)->where('is_default', true)->first();

        if ($provider !== null && $provider->kind === 's3') {
            return [$this->build($provider), 'provider:'.$provider->id, $provider->id];
        }

        $name = $this->defaultName();

        return [Storage::disk($name), $name, $provider?->id];
    }

    public function forAsset(MediaAsset $asset): Filesystem
    {
        if ($asset->storage_provider_id !== null) {
            $provider = StorageProvider::query()->where('household_id', $asset->household_id)->whereKey($asset->storage_provider_id)->first();
            if ($provider !== null && $provider->kind === 's3') {
                return $this->build($provider);
            }
        }

        return Storage::disk(str_starts_with($asset->disk, 'provider:') ? $this->defaultName() : $asset->disk);
    }

    public function build(StorageProvider $provider): Filesystem
    {
        $c = (array) $provider->config;

        return Storage::build([
            'driver' => 's3',
            'key' => (string) ($c['key'] ?? ''),
            'secret' => (string) ($c['secret'] ?? ''),
            'region' => (string) ($c['region'] ?? 'auto'),
            'bucket' => (string) ($c['bucket'] ?? ''),
            'endpoint' => ($c['endpoint'] ?? '') !== '' ? (string) $c['endpoint'] : null,
            'use_path_style_endpoint' => (bool) ($c['path_style'] ?? true),
            'visibility' => 'private',
            'throw' => true,
        ]);
    }
}
