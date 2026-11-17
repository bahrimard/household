<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Location\Domain\RetentionPolicy;
use App\Modules\Location\Models\LocationSetting;
use Illuminate\Auth\Access\AuthorizationException;

/** Pengaturan retensi lokasi: pemilik data, atau walinya untuk anak. */
final class SettingsService
{
    public function __construct(private readonly LocationAccess $access, private readonly Auditor $auditor) {}

    public function retentionDays(string $userId): int
    {
        return (int) (LocationSetting::query()->whereKey($userId)->value('retention_days') ?? RetentionPolicy::DEFAULT_DAYS);
    }

    public function setRetention(string $actingUserId, string $householdId, string $subjectUserId, mixed $days): int
    {
        $days = RetentionPolicy::validate($days);

        if ($actingUserId === $subjectUserId) {
            $this->access->assertCanShare($actingUserId, $householdId);
        } elseif (! $this->access->isMember($subjectUserId, $householdId) || ! $this->access->isGuardianOf($actingUserId, $subjectUserId, $householdId)) {
            throw new AuthorizationException('Hanya pemilik data atau walinya yang dapat mengubah masa simpan.');
        }

        LocationSetting::query()->updateOrCreate(['user_id' => $subjectUserId], ['retention_days' => $days, 'updated_by_user_id' => $actingUserId]);
        $this->auditor->record('location.retention_changed', $householdId, 'user', $subjectUserId, ['retention_days' => $days], $actingUserId);

        return $days;
    }
}
