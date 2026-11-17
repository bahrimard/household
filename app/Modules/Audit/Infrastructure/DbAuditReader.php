<?php

declare(strict_types=1);

namespace App\Modules\Audit\Infrastructure;

use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Audit\Data\AuditEntry;
use Illuminate\Support\Facades\DB;

final class DbAuditReader implements AuditReader
{
    public function forSubject(string $subjectType, string $subjectId, int $limit = 100): array
    {
        return DB::table('audit_logs')
            ->where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->orderBy('created_at')->limit(max(1, min($limit, 500)))
            ->get(['action', 'user_id', 'created_at'])
            ->map(fn ($r) => new AuditEntry((string) $r->action, $r->user_id !== null ? (string) $r->user_id : null, (string) $r->created_at))
            ->all();
    }
}
