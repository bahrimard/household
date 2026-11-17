<?php

declare(strict_types=1);

namespace App\Modules\Location\Infrastructure;

use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Location\Models\EmergencyIncident;
use App\Modules\Location\Models\LocationPermission;
use App\Modules\Location\Models\LocationRecord;
use App\Modules\Location\Models\LocationSetting;
use App\Modules\Location\Models\LocationShare;

/** Ekspor data pribadi (PRD §16.3): pemilik berhak atas koordinatnya sendiri, sehingga didekripsi di sini. */
final class LocationDataExporter implements PersonalDataExporter
{
    public function key(): string
    {
        return 'location';
    }

    public function export(string $userId): array
    {
        return [
            'retention_days' => LocationSetting::query()->whereKey($userId)->value('retention_days'),
            'permissions_granted_by_me' => array_map($this->permissionRow(...), LocationPermission::query()->where('subject_user_id', $userId)->get()->all()),
            'permissions_granted_to_me' => array_map($this->permissionRow(...), LocationPermission::query()->where('viewer_user_id', $userId)->get()->all()),
            'shares' => array_map($this->shareRow(...), LocationShare::query()->where('user_id', $userId)->orderBy('started_at')->get()->all()),
            'records' => array_map($this->recordRow(...), LocationRecord::query()->where('user_id', $userId)->orderBy('recorded_at')->get()->all()),
            'incidents' => array_map($this->incidentRow(...), EmergencyIncident::query()->where('user_id', $userId)->orderBy('created_at')->get()->all()),
        ];
    }

    /** @return array<string, mixed> */
    private function permissionRow(LocationPermission $p): array
    {
        return [
            'household_id' => $p->household_id, 'subject_user_id' => $p->subject_user_id, 'viewer_user_id' => $p->viewer_user_id,
            'scope' => $p->scope, 'consent_version' => $p->consent_version, 'guardian_managed' => $p->guardian_managed,
            'granted_at' => $p->granted_at?->toIso8601String(), 'expires_at' => $p->expires_at?->toIso8601String(),
            'revoked_at' => $p->revoked_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function shareRow(LocationShare $s): array
    {
        return [
            'household_id' => $s->household_id, 'precision' => $s->precision_mode, 'status' => $s->status, 'save_history' => $s->save_history,
            'started_at' => $s->started_at?->toIso8601String(), 'stopped_at' => $s->stopped_at?->toIso8601String(), 'expires_at' => $s->expires_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function recordRow(LocationRecord $r): array
    {
        return [
            'household_id' => $r->household_id, 'latitude' => $r->latitude, 'longitude' => $r->longitude,
            'accuracy_m' => $r->accuracy_m, 'speed_mps' => $r->speed_mps, 'battery_pct' => $r->battery_pct,
            'recorded_at' => $r->recorded_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function incidentRow(EmergencyIncident $i): array
    {
        return [
            'household_id' => $i->household_id, 'kind' => $i->kind, 'status' => $i->status, 'latitude' => $i->latitude, 'longitude' => $i->longitude,
            'message' => $i->message, 'created_at' => $i->created_at?->toIso8601String(), 'resolved_at' => $i->resolved_at?->toIso8601String(),
        ];
    }
}
