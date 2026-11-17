<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Reporting\Models\IntegrationConnection;
use App\Modules\Reporting\Models\ReportDefinition;

/** Ekspor data pribadi: koneksi integrasi TANPA token, dan laporan tersimpan. */
final class ReportingDataExporter implements PersonalDataExporter
{
    public function key(): string
    {
        return 'reporting';
    }

    public function export(string $userId): array
    {
        return [
            'integrations' => IntegrationConnection::query()->where('user_id', $userId)->orderBy('created_at')->get()->map(fn (IntegrationConnection $c) => [
                'provider' => $c->provider, 'scopes' => $c->scopes,
                'connected_at' => $c->created_at?->toIso8601String(), 'expires_at' => $c->expires_at?->toIso8601String(),
                'revoked_at' => $c->revoked_at?->toIso8601String(),
            ])->all(),
            'saved_reports' => ReportDefinition::query()->where('user_id', $userId)->orderBy('name')->get()->map(fn (ReportDefinition $d) => [
                'household_id' => $d->household_id, 'name' => $d->name, 'report_key' => $d->report_key,
                'parameters' => $d->parameters, 'visibility' => $d->visibility,
            ])->all(),
        ];
    }
}
