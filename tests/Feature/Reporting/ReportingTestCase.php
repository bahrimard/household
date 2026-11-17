<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Infrastructure\Google\GoogleCredentials;
use App\Modules\Reporting\Models\IntegrationConnection;
use Tests\FeatureTestCase;

abstract class ReportingTestCase extends FeatureTestCase
{
    protected function web(User $user, ?string $householdId = null): static
    {
        app('auth')->forgetGuards();
        $this->actingAs($user);
        if ($householdId !== null) {
            $this->withSession(['household_id' => $householdId]);
        }

        return $this;
    }

    protected function withGoogleCredentials(): void
    {
        config(['services.google.client_id' => 'test-client-id', 'services.google.client_secret' => 'test-client-secret']);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function connection(User $user, array $attributes = []): IntegrationConnection
    {
        return IntegrationConnection::query()->create($attributes + [
            'user_id' => $user->id, 'provider' => 'google', 'access_token' => 'access-1', 'refresh_token' => 'refresh-1',
            'scopes' => GoogleCredentials::scopes(), 'expires_at' => now()->addHour(),
        ]);
    }
}
