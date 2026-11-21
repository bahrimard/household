<?php

declare(strict_types=1);

namespace App\Modules\Reference;

use App\Modules\Reference\Console\ImportPostalCodes;
use App\Modules\Reference\Console\ImportRegions;
use App\Modules\Reference\Console\SyncReferenceData;
use App\Modules\Reference\Contracts\PostalCodeDirectory;
use App\Modules\Reference\Contracts\ReferenceLookup;
use App\Modules\Reference\Contracts\RegionDirectory;
use App\Modules\Reference\Infrastructure\EloquentPostalCodeDirectory;
use App\Modules\Reference\Infrastructure\EloquentReferenceLookup;
use App\Modules\Reference\Infrastructure\EloquentRegionDirectory;
use App\Modules\Reference\Infrastructure\ReferenceCache;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;

final class ReferenceServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Reference';
    }

    public function register(): void
    {
        $this->app->singleton(ReferenceCache::class);
        $this->app->bind(RegionDirectory::class, EloquentRegionDirectory::class);
        $this->app->bind(ReferenceLookup::class, EloquentReferenceLookup::class);
        $this->app->bind(PostalCodeDirectory::class, EloquentPostalCodeDirectory::class);
    }

    protected function bootModule(): void
    {
        $this->app->make(NavRegistry::class)->add('reference', 'Data Referensi', 'reference.index', 97, 'reference.view', 'reference.*');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncReferenceData::class, ImportRegions::class, ImportPostalCodes::class]);
        }
    }
}
