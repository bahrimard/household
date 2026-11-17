<?php

declare(strict_types=1);

namespace Tests\Feature\Planning;

use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Planning\Application\EventService;
use App\Modules\Planning\Domain\RecurrenceRule;
use App\Modules\Planning\Models\Event;
use Tests\FeatureTestCase;
use Tests\Support\World;

abstract class PlanningTestCase extends FeatureTestCase
{
    protected User $owner;

    protected Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = World::user('Pemilik Rumah');
        $this->household = World::household($this->owner);
    }

    /** @param  array<string, mixed>  $extra */
    protected function makeEvent(User $by, array $extra = [], ?Household $household = null, ?RecurrenceRule $rule = null): Event
    {
        return app(EventService::class)->create($by->id, ($household ?? $this->household)->id, $extra + [
            'kind' => 'event', 'title' => 'Makan malam keluarga',
            'starts_at' => '2026-12-10T19:00', 'ends_at' => '2026-12-10T21:00', 'timezone' => 'Asia/Jakarta',
        ], $rule);
    }

    /** @return array<string, mixed> */
    protected function payload(array $override = []): array
    {
        return $override + [
            'kind' => 'event', 'title' => 'Arisan RT', 'starts_at' => '2026-12-12T10:00', 'ends_at' => '2026-12-12T12:00', 'timezone' => 'Asia/Jakarta',
        ];
    }
}
