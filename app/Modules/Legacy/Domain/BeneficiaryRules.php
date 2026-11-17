<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Domain;

use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;

/** Aturan penerima manfaat wasiat: persentase string desimal, total tidak melebihi 100. */
final class BeneficiaryRules
{
    /** @param  list<string|null>  $percents */
    public static function assertTotal(array $percents): void
    {
        $total = '0';
        foreach ($percents as $p) {
            if ($p === null || $p === '') {
                continue;
            }
            try {
                $value = Decimal::normalize($p);
            } catch (\InvalidArgumentException) {
                throw new DomainRuleViolation('Persentase bagian harus berupa angka.', 'beneficiaries');
            }
            if (Decimal::cmp($value, '0') < 0 || Decimal::cmp($value, '100') > 0) {
                throw new DomainRuleViolation('Persentase bagian harus antara 0 dan 100.', 'beneficiaries');
            }
            $total = Decimal::add($total, $value);
        }
        if (Decimal::cmp($total, '100') > 0) {
            throw new DomainRuleViolation('Total persentase bagian melebihi 100%.', 'beneficiaries');
        }
    }
}
