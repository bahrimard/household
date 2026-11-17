<?php

declare(strict_types=1);

namespace Tests\Feature\Location;

use App\Modules\Family\Application\ManagedAccountService;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Location\Application\ConsentService;
use App\Modules\Location\Application\LocationIngest;
use App\Modules\Location\Application\SharingService;
use App\Modules\Location\Domain\SharePrecision;
use App\Modules\Planning\Contracts\Notifier;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** Dasar tes Location: Notifier palsu terpasang, plus pembantu skenario keluarga. */
abstract class LocationTestCase extends FeatureTestCase
{
    protected FakeNotifier $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new FakeNotifier;
        $this->app->instance(Notifier::class, $this->notifier);
    }

    /** @return array{owner: User, household: Household, ani: User, budi: User} */
    protected function family(): array
    {
        $owner = World::user('Ayah Pemilik');
        $household = World::household($owner);
        $ani = World::member($household, $owner, 'member', 'Ani Anggota');
        $budi = World::member($household, $owner, 'member', 'Budi Anggota');

        return ['owner' => $owner, 'household' => $household, 'ani' => $ani, 'budi' => $budi];
    }

    protected function web(User $user, ?string $householdId = null): static
    {
        app('auth')->forgetGuards();
        $this->actingAs($user);
        if ($householdId !== null) {
            $this->withSession(['household_id' => $householdId]);
        }

        return $this;
    }

    protected function api(User $user): static
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs($user, ['*']);

        return $this;
    }

    /** @return array<string, string> */
    protected function h(string $householdId): array
    {
        return ['X-Household-Id' => $householdId];
    }

    /** Pemilik lokasi memberi izin lewat layanan (persetujuan eksplisit). */
    protected function consent(User $subject, User $viewer, string $householdId, array $scopes = ['live'], ?CarbonInterface $expiresAt = null): void
    {
        app(ConsentService::class)->grant($subject->id, $householdId, $subject->id, $viewer->id, $scopes, $expiresAt, true);
    }

    protected function share(User $user, string $householdId, string $precision = 'exact', ?int $minutes = 60, bool $history = false): void
    {
        app(SharingService::class)->start($user->id, $householdId, SharePrecision::from($precision), $minutes, $history);
    }

    /** @param  list<array<string, mixed>>  $points */
    protected function ingest(User $user, string $householdId, array $points): array
    {
        return app(LocationIngest::class)->ingest($user->id, $householdId, $points);
    }

    /** @return array<string, mixed> */
    protected function point(float $lat = -6.2, float $lng = 106.8, ?\DateTimeInterface $at = null): array
    {
        return ['latitude' => $lat, 'longitude' => $lng, 'accuracy' => 12.5, 'battery' => 80, 'recorded_at' => ($at ?? now())->format('c')];
    }

    /** Buat anak yang dikelola wali (akun + relasi wali + peran child). */
    protected function child(Household $household, User $guardian, string $name = 'Si Kecil'): User
    {
        $personId = app(ManagedAccountService::class)->createChildAccount(
            $household->id, $guardian->id, $name, 'anak-'.uniqid().'@example.test', 'Rahasia-Aman-123', now()->subYears(10)->toDateString(),
        );

        return User::query()->findOrFail(DB::table('person_user_links')->where('person_id', $personId)->value('user_id'));
    }
}
