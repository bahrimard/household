<?php

declare(strict_types=1);

namespace App\Modules\Communication\Application;

/** Port: siapa wali (orang tua/wali) seorang anak. Adapter membaca relasi dari modul Family. */
interface GuardianDirectory
{
    /** @return list<string> person id wali/orang tua aktif dari anak */
    public function guardianPersonIds(string $childPersonId): array;
}
