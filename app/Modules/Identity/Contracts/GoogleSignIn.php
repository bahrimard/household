<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

/** Apakah masuk/daftar dengan Google aktif di instalasi ini (kredensial OAuth terisi). Dipakai modul lain untuk menampilkan tombolnya. */
interface GoogleSignIn
{
    public function enabled(): bool;
}
