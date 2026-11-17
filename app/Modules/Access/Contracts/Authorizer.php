<?php

declare(strict_types=1);

namespace App\Modules\Access\Contracts;

use App\Modules\Access\Data\ResourceContext;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Titik tunggal keputusan otorisasi sisi server. Default tolak (deny by default).
 *
 * Evaluasi menggabungkan: status akun, keanggotaan rumah tangga aktif, peran → izin,
 * kepemilikan resource, klasifikasi data, dan kebijakan berbagi eksplisit.
 */
interface Authorizer
{
    public function allows(?string $userId, string $permission, ?ResourceContext $context = null): bool;

    /** @throws AuthorizationException */
    public function authorize(?string $userId, string $permission, ?ResourceContext $context = null): void;
}
