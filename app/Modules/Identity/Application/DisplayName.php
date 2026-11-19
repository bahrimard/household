<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use Illuminate\Support\Str;

/** Nama awal bila pendaftar tidak mengisinya (mis. lewat undangan). Pengguna bisa mengubahnya kapan saja di profil. */
final class DisplayName
{
    public static function fromEmail(string $email): string
    {
        $local = Str::before(mb_strtolower(trim($email)), '@');
        $local = Str::before($local, '+'); // buang sub-alamat: budi+keluarga@ → budi
        $words = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $local));

        return $words === '' ? 'Anggota Baru' : Str::limit(Str::title($words), 120, '');
    }
}
