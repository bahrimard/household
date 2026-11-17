<?php

declare(strict_types=1);

namespace App\Shared\Support;

/**
 * Widget dasbor (PRD §18.2). Modul mendaftarkan implementasinya dengan tag "dashboard-widget".
 * Widget bertanggung jawab memeriksa izin sendiri dan mengembalikan null bila tidak ada yang ditampilkan.
 */
interface DashboardWidget
{
    public const TAG = 'dashboard-widget';

    public function order(): int;

    /** @return string|null HTML (hasil render view Blade, sudah ter-escape) */
    public function render(string $householdId, string $userId): ?string;
}
