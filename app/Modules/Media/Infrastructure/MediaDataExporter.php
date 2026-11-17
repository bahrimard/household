<?php

declare(strict_types=1);

namespace App\Modules\Media\Infrastructure;

use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use Illuminate\Support\Facades\DB;

/** Ekspor data pribadi Media: metadata media milik pengguna (bukan isi berkas), aktivitas, album, pekerjaan unggah. */
final class MediaDataExporter implements PersonalDataExporter
{
    public function __construct(private readonly MembershipLookup $memberships) {}

    public function key(): string
    {
        return 'media';
    }

    public function export(string $userId): array
    {
        $personId = $this->memberships->personIdForUser($userId);

        $media = $personId === null ? collect() : DB::table('media_assets as m')->leftJoin('media_metadata as md', 'md.media_asset_id', '=', 'm.id')
            ->where('m.owner_person_id', $personId)
            ->get(['m.id', 'm.household_id', 'm.type', 'm.original_name', 'm.caption', 'm.mime', 'm.size', 'm.sha256', 'm.captured_at', 'm.status', 'm.classification', 'm.created_at', 'md.width', 'md.height', 'md.gps_lat', 'md.gps_lng']);

        return [
            'media_assets' => $media,
            'activities_created' => DB::table('activity_records')->where('created_by_user_id', $userId)->get(['id', 'household_id', 'title', 'kind', 'starts_on', 'ends_on', 'status']),
            'activities_participating' => $personId === null ? [] : DB::table('activity_records as a')->join('activity_participants as p', 'p.activity_id', '=', 'a.id')
                ->where('p.person_id', $personId)->get(['a.id', 'a.title', 'a.starts_on', 'a.ends_on']),
            'albums' => DB::table('albums')->where('created_by_user_id', $userId)->get(['id', 'household_id', 'name', 'description']),
            'upload_jobs' => DB::table('upload_jobs')->where('user_id', $userId)->get(['id', 'media_asset_id', 'target', 'status', 'attempts', 'last_error', 'created_at']),
            'external_links' => DB::table('media_external_links')->where('created_by_user_id', $userId)->get(['id', 'provider', 'url', 'privacy', 'status', 'title']),
        ];
    }
}
