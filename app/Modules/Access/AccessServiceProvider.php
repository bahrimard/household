<?php

declare(strict_types=1);

namespace App\Modules\Access;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Access\Infrastructure\DbSharingPolicies;
use App\Modules\Access\Infrastructure\PolicyAuthorizer;
use App\Shared\Support\ModuleProvider;

final class AccessServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Access';
    }

    public function register(): void
    {
        $this->app->scoped(Authorizer::class, PolicyAuthorizer::class);
        $this->app->singleton(SharingPolicies::class, DbSharingPolicies::class);
    }
}
