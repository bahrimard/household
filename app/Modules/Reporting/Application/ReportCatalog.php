<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Data\ReportLink;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Pusat Laporan: mengumpulkan laporan dari semua ReportProvider bertag, difilter izin pengguna di rumah tangga
 * aktif. Modul pemilik laporan tetap mengotorisasi di halaman laporannya sendiri; ini hanya menyaring tautan.
 */
final class ReportCatalog
{
    public function __construct(private readonly Authorizer $authorizer) {}

    /** @return array<string, list<ReportLink>> dikelompokkan per modul */
    public function visibleFor(string $userId, string $householdId): array
    {
        $groups = [];
        foreach ($this->all() as $link) {
            if (! Route::has($link->routeName) || ! $this->authorizer->allows($userId, $link->permission, ResourceContext::household($householdId))) {
                continue;
            }
            $groups[$link->module][] = $link;
        }
        ksort($groups);

        return $groups;
    }

    public function find(string $userId, string $householdId, string $key): ?ReportLink
    {
        foreach ($this->visibleFor($userId, $householdId) as $links) {
            foreach ($links as $link) {
                if ($link->key === $key) {
                    return $link;
                }
            }
        }

        return null;
    }

    /** @return list<ReportLink> unik per key; provider yang error dilewati */
    private function all(): array
    {
        $links = [];
        try {
            /** @var iterable<ReportProvider> $providers */
            $providers = app()->tagged(ReportProvider::TAG);
            foreach ($providers as $provider) {
                try {
                    foreach ($provider->reports() as $link) {
                        if ($link instanceof ReportLink) {
                            $links[$link->key] ??= $link;
                        }
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return array_values($links);
    }
}
