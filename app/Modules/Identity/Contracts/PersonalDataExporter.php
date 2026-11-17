<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

/**
 * Setiap modul yang menyimpan data pribadi mendaftarkan eksportir lewat tag "personal-data-exporter"
 * agar ekspor data pengguna (PRD §16.3) mencakup semuanya.
 */
interface PersonalDataExporter
{
    public const TAG = 'personal-data-exporter';

    public function key(): string;

    /** @return array<string, mixed> */
    public function export(string $userId): array;
}
