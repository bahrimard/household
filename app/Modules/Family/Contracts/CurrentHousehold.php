<?php

declare(strict_types=1);

namespace App\Modules\Family\Contracts;

use App\Modules\Family\Data\HouseholdView;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Rumah tangga aktif pada sesi pengguna. Selalu divalidasi terhadap keanggotaan aktif. */
interface CurrentHousehold
{
    public function id(): ?string;

    /** @throws HttpException 409 bila belum ada rumah tangga aktif */
    public function requireId(): string;

    public function view(): ?HouseholdView;

    public function switchTo(string $householdId): void;
}
