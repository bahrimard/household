<?php

declare(strict_types=1);

namespace App\Modules\Audit\Infrastructure;

use App\Modules\Audit\Contracts\Auditor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DbAuditor implements Auditor
{
    public function record(
        string $action,
        ?string $householdId = null,
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $metadata = [],
        ?string $userId = null,
    ): void {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $userId ?? $this->currentUserId(),
            'household_id' => $householdId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'ip_address' => $this->ip(),
            'user_agent' => $this->userAgent(),
            'created_at' => now(),
        ]);
    }

    public function fileAccess(
        string $fileType,
        string $fileId,
        string $action,
        ?string $householdId = null,
        ?string $userId = null,
    ): void {
        DB::table('file_access_logs')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $userId ?? $this->currentUserId(),
            'household_id' => $householdId,
            'file_type' => $fileType,
            'file_id' => $fileId,
            'action' => $action,
            'ip_address' => $this->ip(),
            'created_at' => now(),
        ]);
    }

    private function currentUserId(): ?string
    {
        $id = auth()->id();

        return $id === null ? null : (string) $id;
    }

    private function ip(): ?string
    {
        return app()->runningInConsole() ? null : request()->ip();
    }

    private function userAgent(): ?string
    {
        return app()->runningInConsole() ? null : Str::limit((string) request()->userAgent(), 250, '');
    }
}
