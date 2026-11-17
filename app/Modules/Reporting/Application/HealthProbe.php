<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

/** Satu pemeriksaan kesehatan. Implementasi tidak boleh membocorkan detail (host, kredensial) ke hasilnya. */
interface HealthProbe
{
    public function name(): string;

    /** @return 'ok'|'fail'|'skipped' */
    public function check(): string;
}
