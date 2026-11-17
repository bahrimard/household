<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Media\Models\MediaAsset;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Ubah, hapus, dan bagikan media. Semua mensyaratkan MediaAccess::canManage dan dicatat di audit. */
final class MediaService
{
    public function __construct(
        private readonly MediaAccess $access,
        private readonly MediaDisk $disks,
        private readonly SharingPolicies $sharing,
        private readonly MembershipLookup $memberships,
        private readonly Auditor $auditor,
    ) {}

    public function update(string $userId, MediaAsset $asset, ?string $caption, DataClassification $classification): MediaAsset
    {
        $this->assertManage($userId, $asset);
        $before = $asset->classification;

        $asset->update(['caption' => $caption === null || trim($caption) === '' ? null : mb_substr(trim($caption), 0, 2000), 'classification' => $classification->value]);

        $this->auditor->record(
            $before !== $classification->value ? 'media.classification_changed' : 'media.updated',
            $asset->household_id, 'media_asset', $asset->id, ['from' => $before, 'to' => $classification->value], $userId,
        );

        return $asset;
    }

    public function delete(string $userId, MediaAsset $asset): void
    {
        $this->assertManage($userId, $asset);
        $disk = $this->disks->forAsset($asset);

        DB::transaction(function () use ($userId, $asset) {
            $this->sharing->revokeAllFor('media_asset', $asset->id);
            $this->auditor->record('media.deleted', $asset->household_id, 'media_asset', $asset->id, ['type' => $asset->type, 'size' => $asset->size], $userId);
            $asset->delete();
        });

        foreach ([$asset->path, $asset->thumb_path] as $path) {
            if ($path !== null) {
                try {
                    $disk->delete($path);
                } catch (Throwable) {
                    // berkas yatim dapat dibersihkan nanti; baris basis data sudah hilang
                }
            }
        }
    }

    public function share(string $userId, MediaAsset $asset, string $personId): void
    {
        $this->assertManage($userId, $asset);
        if ($personId === $asset->owner_person_id) {
            throw new DomainRuleViolation('Pemilik sudah memiliki akses.', 'person_id');
        }
        if (! $this->memberships->isActiveMemberPerson($personId, $asset->household_id)) {
            throw new DomainRuleViolation('Penerima harus anggota aktif rumah tangga ini.', 'person_id');
        }
        if (DB::table('media_shares')->where('media_asset_id', $asset->id)->where('person_id', $personId)->exists()) {
            return;
        }

        $policyId = $this->sharing->share('media_asset', $asset->id, 'person', $personId, 'view', $asset->owner_person_id, $asset->household_id, $userId);
        DB::table('media_shares')->insert([
            'id' => (string) Str::uuid7(), 'media_asset_id' => $asset->id, 'person_id' => $personId, 'policy_id' => $policyId,
            'shared_by_user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function unshare(string $userId, MediaAsset $asset, string $shareId): void
    {
        $this->assertManage($userId, $asset);
        $row = DB::table('media_shares')->where('media_asset_id', $asset->id)->where('id', $shareId)->first();
        if ($row === null) {
            return;
        }
        if ($row->policy_id !== null) {
            $this->sharing->revoke((string) $row->policy_id, $userId);
        }
        DB::table('media_shares')->where('id', $shareId)->delete();
    }

    private function assertManage(string $userId, MediaAsset $asset): void
    {
        if (! $this->access->canManage($userId, $asset)) {
            throw new AuthorizationException('Anda tidak dapat mengelola media ini.');
        }
    }
}
