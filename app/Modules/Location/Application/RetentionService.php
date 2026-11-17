<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Location\Domain\RetentionPolicy;
use Illuminate\Support\Facades\DB;

/** Retensi data lokasi (PRD §10.3): hapus rekaman melewati masa simpan pengguna, rapikan sesi & insiden lama. */
final class RetentionService
{
    public function __construct(private readonly Auditor $auditor) {}

    /** @return array{records: int, incidents_scrubbed: int, shares_expired: int} */
    public function purge(): array
    {
        $default = RetentionPolicy::DEFAULT_DAYS;

        // Masa simpan per pengguna (default 30 hari bila belum diatur).
        $records = DB::delete(
            'DELETE FROM location_records r WHERE r.recorded_at < now() - make_interval(days => COALESCE((SELECT s.retention_days FROM location_settings s WHERE s.user_id = r.user_id), ?))',
            [$default],
        );

        // Insiden lama: koordinat dan pesan dihapus, catatan kejadian (jenis, waktu, status) tetap sebagai jejak.
        $incidents = DB::update(
            'UPDATE emergency_incidents i SET latitude = NULL, longitude = NULL, message = NULL, scrubbed_at = now(), updated_at = now()
             WHERE i.scrubbed_at IS NULL AND (i.latitude IS NOT NULL OR i.longitude IS NOT NULL OR i.message IS NOT NULL)
               AND i.created_at < now() - make_interval(days => COALESCE((SELECT s.retention_days FROM location_settings s WHERE s.user_id = i.user_id), ?))',
            [$default],
        );

        $expired = DB::update(
            "UPDATE location_shares SET status = 'expired', stopped_at = expires_at, updated_at = now() WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= now()",
        );

        if ($records + $incidents + $expired > 0) {
            $this->auditor->record('location.retention_purged', null, 'location', null, [
                'records' => $records, 'incidents_scrubbed' => $incidents, 'shares_expired' => $expired,
            ]);
        }

        return ['records' => $records, 'incidents_scrubbed' => $incidents, 'shares_expired' => $expired];
    }
}
