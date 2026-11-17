<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Models\Person;
use App\Modules\Family\Models\RelationshipType;
use App\Modules\Identity\Contracts\UserRegistrar;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Alur wali untuk anak di bawah umur (PRD §5.6): akun anak dibuat dan dikelola oleh wali,
 * lengkap dengan relasi perwalian dan keanggotaan berperan "child".
 */
final class ManagedAccountService
{
    public function __construct(
        private readonly UserRegistrar $registrar,
        private readonly MemberService $members,
        private readonly RelationshipService $relationships,
        private readonly Auditor $auditor,
    ) {}

    /** @return string person id anak */
    public function createChildAccount(string $householdId, string $guardianUserId, string $name, string $email, string $password, string $birthDate): string
    {
        if (Carbon::parse($birthDate)->age >= 18) {
            throw new DomainRuleViolation('Akun yang dikelola wali hanya untuk anak di bawah 18 tahun.', 'birth_date');
        }
        $guardianPerson = DB::table('person_user_links')->where('user_id', $guardianUserId)->value('person_id');
        if ($guardianPerson === null) {
            throw new DomainRuleViolation('Wali tidak memiliki identitas person.');
        }

        return DB::transaction(function () use ($householdId, $guardianUserId, $guardianPerson, $name, $email, $password, $birthDate) {
            $user = $this->registrar->registerManaged($name, $email, $password, $guardianUserId);
            $childPersonId = (string) DB::table('person_user_links')->where('user_id', $user->id)->value('person_id');

            Person::query()->whereKey($childPersonId)->update(['birth_date' => $birthDate]);
            $this->members->add($householdId, $childPersonId, 'child', $guardianUserId);

            $guardianType = RelationshipType::query()->where('key', 'guardian')->whereNull('household_id')->firstOrFail();
            $this->relationships->create($guardianUserId, (string) $guardianPerson, $childPersonId, $guardianType->id, [
                'start_date' => now()->toDateString(), 'verification_status' => 'confirmed',
            ]);
            $this->auditor->record('member.child_account_created', $householdId, 'person', $childPersonId, [], $guardianUserId);

            return $childPersonId;
        });
    }
}
