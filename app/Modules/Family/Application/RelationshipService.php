<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Models\Person;
use App\Modules\Family\Models\Relationship;
use App\Modules\Family\Models\RelationshipType;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Relasi antar person (PRD §5.2, §5.3, §15.5). Tidak ada batasan satu pasangan; yang dijaga adalah konsistensi:
 * tidak ke diri sendiri, tidak duplikat aktif, dan silsilah orang tua→anak tidak boleh melingkar.
 */
final class RelationshipService
{
    public function __construct(
        private readonly Auditor $auditor,
        private readonly FamilyAccess $access,
    ) {}

    /** @param  array{start_date?: ?string, end_date?: ?string, notes?: ?string, verification_status?: ?string}  $attrs */
    public function create(string $actorUserId, string $fromPersonId, string $toPersonId, string $typeId, array $attrs = []): Relationship
    {
        if ($fromPersonId === $toPersonId) {
            throw new DomainRuleViolation('Relasi tidak boleh ke diri sendiri.');
        }
        $from = Person::query()->find($fromPersonId);
        $to = Person::query()->find($toPersonId);
        if ($from === null || $to === null) {
            throw new DomainRuleViolation('Person tidak ditemukan.');
        }
        if (! $this->access->canEdit($actorUserId, $fromPersonId) && ! $this->access->canEdit($actorUserId, $toPersonId)) {
            throw new DomainRuleViolation('Anda tidak berwenang membuat relasi antara kedua orang ini.');
        }
        if (! $this->access->canView($actorUserId, $fromPersonId) || ! $this->access->canView($actorUserId, $toPersonId)) {
            throw new DomainRuleViolation('Salah satu person tidak dapat Anda akses.');
        }

        $type = RelationshipType::query()->find($typeId);
        if ($type === null) {
            throw new DomainRuleViolation('Tipe relasi tidak dikenal.', 'relationship_type_id');
        }

        return DB::transaction(function () use ($actorUserId, $fromPersonId, $toPersonId, $type, $attrs) {
            // Kunci kedua person agar pengecekan siklus tidak balapan dengan penambahan relasi lain.
            DB::table('persons')->whereIn('id', [$fromPersonId, $toPersonId])->orderBy('id')->lockForUpdate()->get('id');

            $this->assertNoDuplicate($fromPersonId, $toPersonId, $type);
            if ($type->is_parental && $this->isAncestor($toPersonId, $fromPersonId)) {
                throw new DomainRuleViolation('Relasi ini akan membuat silsilah melingkar (seseorang menjadi leluhur dirinya sendiri).');
            }

            $relationship = Relationship::query()->create([
                'from_person_id' => $fromPersonId,
                'to_person_id' => $toPersonId,
                'relationship_type_id' => $type->id,
                'start_date' => $attrs['start_date'] ?? null,
                'end_date' => $attrs['end_date'] ?? null,
                'status' => ! empty($attrs['end_date']) ? 'ended' : 'active',
                'notes' => $attrs['notes'] ?? null,
                'verification_status' => $attrs['verification_status'] ?? 'unverified',
                'created_by_user_id' => $actorUserId,
            ]);
            $this->auditor->record('relationship.created', null, 'relationship', $relationship->id, [
                'type' => $type->key, 'from' => $fromPersonId, 'to' => $toPersonId,
            ], $actorUserId);

            return $relationship;
        });
    }

    /** Mengakhiri relasi (mis. perceraian, berakhirnya perwalian) tanpa menghapus riwayat. */
    public function end(string $actorUserId, string $relationshipId, string $endDate): Relationship
    {
        $relationship = $this->editable($actorUserId, $relationshipId);
        if ($relationship->start_date !== null && $endDate < $relationship->start_date->toDateString()) {
            throw new DomainRuleViolation('Tanggal berakhir tidak boleh sebelum tanggal mulai.', 'end_date');
        }
        $relationship->forceFill(['end_date' => $endDate, 'status' => 'ended'])->save();
        $this->auditor->record('relationship.ended', null, 'relationship', $relationship->id, ['end_date' => $endDate], $actorUserId);

        return $relationship;
    }

    public function delete(string $actorUserId, string $relationshipId): void
    {
        $relationship = $this->editable($actorUserId, $relationshipId);
        if ($relationship->verification_status === 'confirmed' && $relationship->created_by_user_id !== $actorUserId) {
            throw new DomainRuleViolation('Relasi yang sudah dikonfirmasi hanya bisa dihapus oleh pembuatnya. Akhiri relasi sebagai gantinya.');
        }
        $relationship->delete();
        $this->auditor->record('relationship.deleted', null, 'relationship', $relationshipId, [], $actorUserId);
    }

    /** Konfirmasi oleh pihak lain (konfirmasi relasi, PRD §5.6). */
    public function confirm(string $actorUserId, string $relationshipId): Relationship
    {
        $relationship = Relationship::query()->findOrFail($relationshipId);
        $actorPerson = DB::table('person_user_links')->where('user_id', $actorUserId)->value('person_id');
        if ($actorPerson === null || ! in_array((string) $actorPerson, [$relationship->from_person_id, $relationship->to_person_id], true)) {
            throw new DomainRuleViolation('Hanya pihak yang terlibat yang dapat mengonfirmasi relasi.');
        }
        if ($relationship->created_by_user_id === $actorUserId) {
            throw new DomainRuleViolation('Relasi harus dikonfirmasi oleh pihak lain.');
        }
        $relationship->forceFill(['verification_status' => 'confirmed', 'confirmed_by_user_id' => $actorUserId, 'confirmed_at' => now()])->save();
        $this->auditor->record('relationship.confirmed', null, 'relationship', $relationship->id, [], $actorUserId);

        return $relationship;
    }

    public function dispute(string $actorUserId, string $relationshipId): Relationship
    {
        $relationship = Relationship::query()->findOrFail($relationshipId);
        $actorPerson = DB::table('person_user_links')->where('user_id', $actorUserId)->value('person_id');
        if ($actorPerson === null || ! in_array((string) $actorPerson, [$relationship->from_person_id, $relationship->to_person_id], true)) {
            throw new DomainRuleViolation('Hanya pihak yang terlibat yang dapat menyanggah relasi.');
        }
        $relationship->forceFill(['verification_status' => 'disputed'])->save();
        $this->auditor->record('relationship.disputed', null, 'relationship', $relationship->id, [], $actorUserId);

        return $relationship;
    }

    /** Apakah $candidateAncestor adalah leluhur (lewat relasi orang tua/wali) dari $personId? */
    public function isAncestor(string $candidateAncestor, string $personId): bool
    {
        $seen = [$personId => true];
        $frontier = [$personId];
        while ($frontier !== []) {
            $parents = DB::table('relationships as r')
                ->join('relationship_types as t', 't.id', '=', 'r.relationship_type_id')
                ->where('t.is_parental', true)
                ->whereIn('r.to_person_id', $frontier)
                ->pluck('r.from_person_id')->map(fn ($v) => (string) $v)->all();

            $frontier = [];
            foreach ($parents as $p) {
                if ($p === $candidateAncestor) {
                    return true;
                }
                if (! isset($seen[$p])) {
                    $seen[$p] = true;
                    $frontier[] = $p;
                }
            }
        }

        return false;
    }

    private function assertNoDuplicate(string $from, string $to, RelationshipType $type): void
    {
        $query = Relationship::query()->where('relationship_type_id', $type->id)->where('status', 'active');
        $query->where(function ($q) use ($from, $to, $type) {
            $q->where(fn ($w) => $w->where('from_person_id', $from)->where('to_person_id', $to));
            if ($type->is_symmetric) {
                $q->orWhere(fn ($w) => $w->where('from_person_id', $to)->where('to_person_id', $from));
            }
        });
        if ($query->exists()) {
            throw new DomainRuleViolation('Relasi yang sama antara kedua orang ini sudah ada dan masih aktif.');
        }
    }

    private function editable(string $actorUserId, string $relationshipId): Relationship
    {
        $relationship = Relationship::query()->findOrFail($relationshipId);
        if (! $this->access->canEdit($actorUserId, $relationship->from_person_id) && ! $this->access->canEdit($actorUserId, $relationship->to_person_id)) {
            throw new DomainRuleViolation('Anda tidak berwenang mengubah relasi ini.');
        }

        return $relationship;
    }
}
