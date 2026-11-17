<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Models\Person;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

final class PersonService
{
    public function __construct(
        private readonly Auditor $auditor,
        private readonly FamilyAccess $access,
        private readonly MemberService $members,
    ) {}

    /**
     * Membuat person tanpa akun (anak kecil, kerabat, anggota yang telah wafat).
     *
     * @param  array<string, mixed>  $data
     * @param  ?string  $householdId  bila diisi, person langsung menjadi anggota rumah tangga itu dengan $roleKey
     */
    public function create(string $actorUserId, array $data, ?string $householdId = null, string $roleKey = 'member'): Person
    {
        $this->validateDates($data);

        return DB::transaction(function () use ($actorUserId, $data, $householdId, $roleKey) {
            $person = Person::query()->create([
                'full_name' => $data['full_name'],
                'nickname' => $data['nickname'] ?? null,
                'gender' => $data['gender'] ?? null,
                'birth_date' => $data['birth_date'] ?? null,
                'death_date' => $data['death_date'] ?? null,
                'is_deceased' => ! empty($data['death_date']) || ! empty($data['is_deceased']),
                'notes' => $data['notes'] ?? null,
                'created_by_user_id' => $actorUserId,
            ]);
            $this->auditor->record('person.created', $householdId, 'person', $person->id, [], $actorUserId);

            if ($householdId !== null) {
                $this->members->add($householdId, $person->id, $roleKey, $actorUserId);
            }

            return $person;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(string $actorUserId, string $personId, array $data): Person
    {
        if (! $this->access->canEdit($actorUserId, $personId)) {
            throw new DomainRuleViolation('Anda tidak berwenang mengubah person ini.');
        }
        $this->validateDates($data);

        $person = Person::query()->findOrFail($personId);
        $person->fill(array_intersect_key($data, array_flip(['full_name', 'nickname', 'gender', 'birth_date', 'death_date', 'notes'])));
        $person->is_deceased = $person->death_date !== null || (bool) ($data['is_deceased'] ?? $person->is_deceased);
        $person->save();
        $this->auditor->record('person.updated', null, 'person', $person->id, [], $actorUserId);

        return $person;
    }

    /** @param  array<string, mixed>  $data */
    private function validateDates(array $data): void
    {
        if (! empty($data['birth_date']) && ! empty($data['death_date']) && $data['death_date'] < $data['birth_date']) {
            throw new DomainRuleViolation('Tanggal wafat tidak boleh sebelum tanggal lahir.', 'death_date');
        }
        if (! empty($data['birth_date']) && $data['birth_date'] > now()->toDateString()) {
            throw new DomainRuleViolation('Tanggal lahir tidak boleh di masa depan.', 'birth_date');
        }
    }
}
