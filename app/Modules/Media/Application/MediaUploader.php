<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Media\Contracts\MalwareScanner;
use App\Modules\Media\Domain\MediaTypePolicy;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaMetadata;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use finfo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Validasi dan penyimpanan unggahan (PRD §12.3, §16.1):
 *  1. MIME dari isi berkas (finfo), daftar putih, ekstensi harus cocok;
 *  2. batas ukuran per jenis dari config;
 *  3. sha256 + deteksi duplikat per rumah tangga;
 *  4. pemindaian malware (gagal-tertutup; terinfeksi → status quarantined, tidak pernah dapat diunduh);
 *  5. nama berkas acak di disk privat (tanpa URL publik), metadata dan thumbnail.
 */
final class MediaUploader
{
    public function __construct(
        private readonly MediaDisk $disks,
        private readonly MalwareScanner $scanner,
        private readonly MetadataExtractor $metadata,
        private readonly ThumbnailMaker $thumbnails,
        private readonly MembershipLookup $memberships,
        private readonly Auditor $auditor,
    ) {}

    public function store(
        string $householdId,
        string $ownerPersonId,
        string $userId,
        UploadedFile $file,
        DataClassification $classification = DataClassification::Shared,
        ?string $activityId = null,
    ): MediaAsset {
        if (! $this->memberships->isActiveMemberPerson($ownerPersonId, $householdId)) {
            throw new DomainRuleViolation('Pemilik media harus anggota aktif rumah tangga.', 'file');
        }
        if ($activityId !== null && ! ActivityRecord::query()->where('household_id', $householdId)->whereKey($activityId)->exists()) {
            throw new DomainRuleViolation('Aktivitas tidak ditemukan.', 'activity_id');
        }
        if (! $file->isValid()) {
            throw new DomainRuleViolation('Unggahan gagal atau melebihi batas server. Coba lagi.', 'file');
        }

        $realPath = $file->getRealPath();
        if ($realPath === false || ! is_file($realPath)) {
            throw new DomainRuleViolation('Berkas tidak dapat dibaca.', 'file');
        }

        $original = $this->cleanName($file->getClientOriginalName());
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($realPath);
        $type = MediaTypePolicy::classify($mime, $extension);
        if ($type === null) {
            throw new DomainRuleViolation('Jenis berkas tidak diizinkan atau ekstensi tidak sesuai isi berkas.', 'file');
        }

        $size = (int) filesize($realPath);
        $maxBytes = (int) config("media.max_kb.{$type}", 10 * 1024) * 1024;
        if ($size <= 0) {
            throw new DomainRuleViolation('Berkas kosong.', 'file');
        }
        if ($size > $maxBytes) {
            throw new DomainRuleViolation(sprintf('Ukuran berkas melebihi batas %d MB untuk jenis %s.', intdiv($maxBytes, 1048576), $type), 'file');
        }

        $sha = hash_file('sha256', $realPath);
        if ($sha === false) {
            throw new DomainRuleViolation('Berkas tidak dapat dibaca.', 'file');
        }
        if (MediaAsset::query()->where('household_id', $householdId)->where('sha256', $sha)->exists()) {
            throw new DomainRuleViolation('Berkas ini sudah ada di arsip (duplikat).', 'duplicate');
        }

        try {
            $scan = $this->scanner->scan($realPath);
        } catch (RuntimeException $e) {
            Log::warning('Pemindai malware tidak tersedia', ['error' => $e::class]);
            throw new DomainRuleViolation('Pemindai keamanan sedang tidak tersedia. Unggahan ditunda, coba lagi nanti.', 'file');
        }
        $quarantined = $scan->infected;

        [$disk, $diskName, $providerId] = $this->disks->forUpload($householdId);
        $name = (string) Str::uuid7().'.'.$extension;
        $dir = ($quarantined ? 'quarantine/' : '').'households/'.$householdId.'/'.now()->format('Y/m');
        $stored = $disk->putFileAs($dir, $file, $name);
        if (! is_string($stored)) {
            throw new DomainRuleViolation('Berkas gagal disimpan. Coba lagi.', 'file');
        }

        $meta = $quarantined ? null : $this->metadata->extract($realPath, $mime, $type);
        $thumbPath = null;
        if (! $quarantined && $type === 'photo') {
            $bytes = $this->thumbnails->make($realPath, $mime);
            if ($bytes !== null) {
                $thumbPath = 'households/'.$householdId.'/thumbs/'.Str::uuid7().'.jpg';
                $disk->put($thumbPath, $bytes);
            }
        }

        try {
            /** @var MediaAsset $asset */
            $asset = DB::transaction(function () use ($householdId, $ownerPersonId, $userId, $type, $diskName, $stored, $thumbPath, $original, $mime, $size, $sha, $meta, $quarantined, $classification, $providerId, $activityId) {
                $asset = MediaAsset::query()->create([
                    'household_id' => $householdId, 'owner_person_id' => $ownerPersonId, 'uploaded_by_user_id' => $userId,
                    'type' => $type, 'disk' => $diskName, 'path' => $stored, 'thumb_path' => $thumbPath,
                    'original_name' => $original, 'mime' => $mime, 'size' => $size, 'sha256' => $sha,
                    'captured_at' => $meta['captured_at'] ?? null,
                    'status' => $quarantined ? 'quarantined' : 'ready',
                    'classification' => $classification->value, 'storage_provider_id' => $providerId, 'activity_id' => $activityId,
                ]);

                if ($meta !== null && ($meta['width'] !== null || $meta['exif'] !== null || $meta['gps'] !== null)) {
                    MediaMetadata::query()->create([
                        'media_asset_id' => $asset->id, 'width' => $meta['width'], 'height' => $meta['height'],
                        'duration_seconds' => $meta['duration'], 'exif' => $meta['exif'],
                        'gps_lat' => $meta['gps']['lat'] ?? null, 'gps_lng' => $meta['gps']['lng'] ?? null,
                    ]);
                }

                return $asset;
            });
        } catch (UniqueConstraintViolationException) {
            $this->cleanup($disk, [$stored, $thumbPath]);
            throw new DomainRuleViolation('Berkas ini sudah ada di arsip (duplikat).', 'duplicate');
        } catch (Throwable $e) {
            $this->cleanup($disk, [$stored, $thumbPath]);
            throw $e;
        }

        if ($quarantined) {
            $this->auditor->record('media.quarantined', $householdId, 'media_asset', $asset->id, ['signature' => Str::limit((string) $scan->signature, 100, ''), 'type' => $type], $userId);
        } else {
            $this->auditor->record('media.uploaded', $householdId, 'media_asset', $asset->id, ['type' => $type, 'size' => $size, 'classification' => $classification->value, 'has_gps' => ($meta['gps'] ?? null) !== null], $userId);
        }

        return $asset;
    }

    /** @param  list<string|null>  $paths */
    private function cleanup(Filesystem $disk, array $paths): void
    {
        foreach ($paths as $path) {
            if ($path !== null) {
                try {
                    $disk->delete($path);
                } catch (Throwable) {
                    // best effort
                }
            }
        }
    }

    private function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
        $name = trim($name);

        return mb_substr($name === '' ? 'berkas' : $name, 0, 255);
    }
}
