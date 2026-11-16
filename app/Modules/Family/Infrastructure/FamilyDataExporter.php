<?php

declare(strict_types=1);

namespace App\Modules\Family\Infrastructure;

use App\Modules\Identity\Contracts\PersonalDataExporter;
use Illuminate\Support\Facades\DB;

final class FamilyDataExporter implements PersonalDataExporter
{
    public function key(): string
    {
        return 'family';
    }

    public function export(string $userId): array
    {
        $personId = DB::table('person_user_links')->where('user_id', $userId)->value('person_id');
        if ($personId === null) {
            return [];
        }

        return [
            'person' => DB::table('persons')->where('id', $personId)->first(),
            'memberships' => DB::table('household_members as hm')->join('households as h', 'h.id', '=', 'hm.household_id')
                ->join('roles as r', 'r.id', '=', 'hm.role_id')
                ->where('hm.person_id', $personId)->get(['h.name as household', 'r.key as role', 'hm.status', 'hm.joined_at', 'hm.left_at']),
            'relationships' => DB::table('relationships as r')->join('relationship_types as t', 't.id', '=', 'r.relationship_type_id')
                ->where(fn ($q) => $q->where('r.from_person_id', $personId)->orWhere('r.to_person_id', $personId))
                ->get(['r.from_person_id', 'r.to_person_id', 't.key as type', 'r.start_date', 'r.end_date', 'r.status']),
        ];
    }
}
