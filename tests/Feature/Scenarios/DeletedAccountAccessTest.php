<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Identity\Application\AccountLifecycle;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Akun yang sudah dianonimkan (dihapus) tidak dapat dipakai lagi: sesi web yang masih terbuka, token API lama, dan
 * login ulang semuanya ditolak, tanpa membuka data rumah tangga.
 */
final class DeletedAccountAccessTest extends FeatureTestCase
{
    use ScenarioHelpers;

    public function test_sesi_dan_token_akun_yang_dihapus_ditolak_di_semua_modul(): void
    {
        $owner = World::user('Pemilik Aktif');
        $household = World::household($owner);
        $leaver = World::member($household, $owner, 'admin', 'Akan Dihapus');
        $token = $leaver->createToken('hp')->plainTextToken;
        $this->actingAs($leaver)->get('/finance')->assertOk();

        app(AccountLifecycle::class)->anonymize($leaver->refresh());
        $this->assertSame('deleted', User::query()->find($leaver->id)->status);

        // Sesi web lama (pengguna dimuat ulang dari DB): tidak lagi mendapat akses.
        $this->forgetAuth();
        $fresh = User::query()->findOrFail($leaver->id);
        foreach (['/finance', '/assets', '/calendar', '/gallery', '/chat', '/location', '/documents', '/household', '/family', '/'] as $url) {
            $response = $this->actingAs($fresh)->withSession(['household_id' => $household->id])->get($url);
            $this->assertNotSame(200, $response->getStatusCode(), "{$url} masih terbuka untuk akun yang dihapus");
            $this->forgetAuth();
        }

        // Token API lama sudah dicabut.
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-Household-Id' => $household->id])->getJson('/api/v1/finance/transactions')->assertStatus(401);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $leaver->id)->count());

        // Login ulang dengan email/kata sandi lama gagal.
        $this->app['auth']->forgetGuards();
        $this->post('/login', ['email' => $leaver->email, 'password' => 'Rahasia-Aman-123'])->assertSessionHasErrors();
        $this->assertGuest();
        // Sanctum untuk pengguna yang statusnya deleted (token baru dibuat paksa) tetap tidak boleh mengakses.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($fresh, ['*']);
        $this->getJson('/api/v1/finance/transactions', ['X-Household-Id' => $household->id])->assertStatus(403);
    }
}
