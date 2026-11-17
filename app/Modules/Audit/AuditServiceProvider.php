<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Audit\Infrastructure\DbAuditor;
use App\Modules\Audit\Infrastructure\DbAuditReader;
use App\Shared\Support\ModuleProvider;

final class AuditServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Audit';
    }

    public function register(): void
    {
        $this->app->singleton(Auditor::class, DbAuditor::class);
        $this->app->singleton(AuditReader::class, DbAuditReader::class);
    }
}
