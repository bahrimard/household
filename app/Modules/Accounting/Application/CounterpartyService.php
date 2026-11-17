<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Models\Counterparty;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\DomainRuleViolation;

final class CounterpartyService
{
    public const TYPES = ['vendor' => 'Penjual/Pemasok', 'customer' => 'Pembeli', 'person' => 'Perorangan', 'institution' => 'Lembaga', 'other' => 'Lainnya'];

    public function __construct(private readonly Auditor $auditor) {}

    /** @param  array<string, mixed>  $data */
    public function create(string $householdId, string $userId, array $data): Counterparty
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            throw new DomainRuleViolation('Nama wajib diisi (maksimal 150 karakter).', 'name');
        }
        $type = (string) ($data['type'] ?? 'other');
        if (! array_key_exists($type, self::TYPES)) {
            throw new DomainRuleViolation('Jenis lawan transaksi tidak valid.', 'type');
        }

        $counterparty = Counterparty::query()->create([
            'household_id' => $householdId, 'name' => $name, 'type' => $type,
            'phone' => isset($data['phone']) ? mb_substr(trim((string) $data['phone']), 0, 40) : null,
            'notes' => isset($data['notes']) ? mb_substr((string) $data['notes'], 0, 2000) : null,
        ]);
        $this->auditor->record('finance.counterparty.created', $householdId, 'counterparty', $counterparty->id, [], $userId);

        return $counterparty;
    }

    /** Nonaktifkan (tidak dihapus agar transaksi posted tetap merujuk). */
    public function setActive(string $householdId, string $id, string $userId, bool $active): Counterparty
    {
        $counterparty = Counterparty::query()->where('household_id', $householdId)->whereKey($id)->first() ?? throw new DomainRuleViolation('Lawan transaksi tidak ditemukan.');
        $counterparty->forceFill(['is_active' => $active])->save();
        $this->auditor->record($active ? 'finance.counterparty.activated' : 'finance.counterparty.deactivated', $householdId, 'counterparty', $id, [], $userId);

        return $counterparty;
    }
}
