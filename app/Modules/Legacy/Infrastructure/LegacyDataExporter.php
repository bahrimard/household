<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Infrastructure;

use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use Illuminate\Support\Facades\DB;

/**
 * Ekspor data pribadi (PRD §16.3): HANYA metadata dokumen/wasiat/penunjukan. Isi berkas dan isi wasiat sangat
 * sensitif sehingga tidak ikut dalam ekspor; ambil lewat aplikasi (terotorisasi dan terjejak).
 */
final class LegacyDataExporter implements PersonalDataExporter
{
    public function key(): string
    {
        return 'legacy';
    }

    public function export(string $userId): array
    {
        $personId = app(MembershipLookup::class)->personIdForUser($userId);

        return [
            'note' => 'Isi berkas dan isi wasiat tidak disertakan karena sangat sensitif; unduh lewat aplikasi.',
            'documents' => $personId === null ? [] : DB::table('documents')->where('owner_person_id', $personId)->whereNull('deleted_at')
                ->get(['id', 'title', 'category', 'classification', 'legacy_shareable', 'created_at'])->all(),
            'wills' => $personId === null ? [] : DB::table('wills')->where('owner_person_id', $personId)->whereNull('deleted_at')
                ->get(['id', 'title', 'status', 'legacy_shareable', 'created_at'])->all(),
            'legacy_contacts_designated' => $personId === null ? [] : DB::table('legacy_contacts')->where('owner_person_id', $personId)
                ->get(['id', 'role', 'activation_policy', 'waiting_period_days', 'revoked_at'])->all(),
            'legacy_contact_for' => DB::table('legacy_contacts')->where('contact_user_id', $userId)->get(['id', 'role', 'revoked_at'])->all(),
            'emergency_requests_made' => DB::table('emergency_access_requests')->where('requester_user_id', $userId)
                ->get(['id', 'status', 'requested_at', 'wait_until', 'decided_at', 'access_expires_at'])->all(),
        ];
    }
}
