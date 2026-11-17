<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Events\HouseholdCreated;
use App\Modules\Family\Models\Household;
use App\Modules\Family\Models\HouseholdMember;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

final class HouseholdService
{
    public function __construct(private readonly Auditor $auditor, private readonly HouseholdAddress $address) {}

    /** @param  array<string, mixed>  $data */
    public function create(string $creatorUserId, array $data): Household
    {
        $personId = DB::table('person_user_links')->where('user_id', $creatorUserId)->value('person_id');
        if ($personId === null) {
            throw new DomainRuleViolation('Akun Anda belum memiliki identitas person.');
        }

        $regionColumns = $this->address->normalize($data);

        return DB::transaction(function () use ($creatorUserId, $data, $personId, $regionColumns) {
            $household = Household::query()->create($regionColumns + [
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'address' => $data['address'] ?? null,
                'postal_code' => $data['postal_code'] ?? null,
                'regional' => $data['regional'] ?? null,
                'state' => $data['state'] ?? null,
                'country_code' => strtoupper($data['country_code'] ?? 'ID'),
                'base_currency' => strtoupper($data['base_currency'] ?? 'IDR'),
                'timezone' => $data['timezone'] ?? 'Asia/Jakarta',
                'created_by_user_id' => $creatorUserId,
            ]);

            HouseholdMember::query()->create([
                'household_id' => $household->id,
                'person_id' => $personId,
                'role_id' => $this->roleId('owner'),
                'added_by_user_id' => $creatorUserId,
            ]);

            $this->auditor->record('household.created', $household->id, 'household', $household->id, ['name' => $household->name], $creatorUserId);
            // Modul lain (mis. Accounting menyiapkan COA bawaan) bereaksi terhadap event ini dalam transaksi yang sama.
            event(new HouseholdCreated($household->id, $household->base_currency, (string) $personId, $creatorUserId));

            return $household;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Household $household, array $data, string $actorUserId): Household
    {
        // Mata uang dasar tidak boleh berubah setelah ada transaksi (dikunci oleh modul Accounting lewat constraint/aturan).
        $regionColumns = $this->address->normalize($data, strtoupper((string) $household->country_code));
        $household->fill($regionColumns + array_intersect_key($data, array_flip([
            'name', 'description', 'address', 'postal_code', 'regional', 'state', 'country_code', 'timezone', 'latitude', 'longitude',
        ])))->save();
        $this->auditor->record('household.updated', $household->id, 'household', $household->id, [], $actorUserId);

        return $household;
    }

    public function archive(Household $household, string $actorUserId): void
    {
        $household->forceFill(['status' => 'archived'])->save();
        $this->auditor->record('household.archived', $household->id, 'household', $household->id, [], $actorUserId);
    }

    public function roleId(string $key): string
    {
        $id = DB::table('roles')->where('key', $key)->value('id');
        if ($id === null) {
            throw new DomainRuleViolation("Peran '{$key}' tidak dikenal.");
        }

        return (string) $id;
    }
}
