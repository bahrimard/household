<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;

/** Aturan kepemilikan aset (PRD §14.4): persen tiap pemilik > 0, tidak ada pemilik ganda, jumlah tepat 100. */
final class OwnershipRules
{
    /**
     * @param  list<array{person_id: string, percent: mixed}>  $owners  kosong = milik bersama rumah tangga
     * @return list<array{person_id: string, percent: string}>
     *
     * @throws DomainRuleViolation
     */
    public static function normalize(array $owners): array
    {
        if ($owners === []) {
            return [];
        }
        $result = [];
        $seen = [];
        $total = '0.0000';
        foreach ($owners as $i => $owner) {
            $personId = (string) ($owner['person_id'] ?? '');
            if ($personId === '') {
                throw new DomainRuleViolation('Pemilik wajib dipilih.', "owners.{$i}.person_id");
            }
            if (isset($seen[$personId])) {
                throw new DomainRuleViolation('Pemilik tidak boleh dipilih lebih dari sekali.', "owners.{$i}.person_id");
            }
            $seen[$personId] = true;
            $percent = Money::percent($owner['percent'] ?? '', "owners.{$i}.percent");
            if (Decimal::cmp($percent, '0') <= 0) {
                throw new DomainRuleViolation('Persentase kepemilikan harus lebih dari 0.', "owners.{$i}.percent");
            }
            $total = Decimal::add($total, $percent);
            $result[] = ['person_id' => $personId, 'percent' => $percent];
        }
        if (Decimal::cmp($total, '100') !== 0) {
            throw new DomainRuleViolation("Total persentase kepemilikan harus tepat 100 (saat ini {$total}).", 'owners');
        }

        return $result;
    }
}
