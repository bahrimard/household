<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Identity\Application\AccountLifecycle;
use App\Modules\Reporting\Infrastructure\Google\GoogleApiException;
use App\Modules\Reporting\Infrastructure\Google\GoogleCredentials;
use App\Modules\Reporting\Infrastructure\Google\TokenManager;
use App\Modules\Reporting\Models\IntegrationConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\World;

final class IntegrationsOAuthTest extends ReportingTestCase
{
    private const KEY = 'google_integration_oauth';

    /** @return array<string, mixed> sesi otorisasi yang sah, dibuat seolah `connect` sudah dijalankan */
    private function oauthSession(string $userId, string $state = 'state-benar-1234567890', int $ageSeconds = 0): array
    {
        return [self::KEY => ['state' => $state, 'verifier' => 'verifier-abc', 'user_id' => $userId, 'at' => time() - $ageSeconds]];
    }

    private function tokenResponse(array $extra = []): array
    {
        return ['access_token' => 'ya29.akses-baru', 'refresh_token' => 'refresh-baru', 'expires_in' => 3599,
            'scope' => implode(' ', GoogleCredentials::scopes()), 'token_type' => 'Bearer', ...$extra];
    }

    public function test_halaman_integrasi_memberi_peringatan_bila_kredensial_kosong(): void
    {
        $user = World::user('Budi');
        World::household($user);

        $this->web($user)->get('/settings/integrations')->assertOk()->assertSee('belum dikonfigurasi')->assertSee('Hubungkan akun Google');
    }

    public function test_connect_tanpa_kredensial_tidak_mengalihkan_ke_google(): void
    {
        $user = World::user('Budi');
        World::household($user);

        $this->web($user)->post('/settings/integrations/google/connect')->assertRedirect(route('settings.integrations'))->assertSessionHasErrors('google');
    }

    public function test_connect_mengalihkan_ke_google_dengan_state_scope_dan_pkce(): void
    {
        $this->withGoogleCredentials();
        $user = World::user('Budi');
        World::household($user);

        $response = $this->web($user)->post('/settings/integrations/google/connect');
        $location = $response->headers->get('Location');
        $response->assertRedirectContains('https://accounts.google.com/o/oauth2/v2/auth?');

        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
        $this->assertSame('test-client-id', $query['client_id']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('offline', $query['access_type']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(route('integrations.google.callback'), $query['redirect_uri']);
        foreach (['calendar.events', 'youtube.upload', 'auth/youtube'] as $scope) {
            $this->assertStringContainsString($scope, $query['scope']);
        }
        $this->assertGreaterThanOrEqual(40, strlen($query['state']));

        $stored = session(self::KEY);
        $this->assertSame($query['state'], $stored['state']);
        $this->assertSame($user->id, $stored['user_id']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $stored['verifier'], true)), '+/', '-_'), '='), $query['code_challenge']);
    }

    public function test_callback_dengan_state_salah_ditolak_tanpa_menukar_kode(): void
    {
        $this->withGoogleCredentials();
        Http::fake();
        $user = World::user('Budi');
        World::household($user);

        $this->withSession($this->oauthSession($user->id));
        $this->web($user)->get('/settings/integrations/google/callback?state=state-palsu&code=abc')
            ->assertRedirect(route('settings.integrations'))->assertSessionHasErrors('google');

        Http::assertNothingSent();
        $this->assertSame(0, IntegrationConnection::query()->count());
    }

    public function test_callback_tanpa_sesi_state_atau_tanpa_parameter_state_ditolak(): void
    {
        $this->withGoogleCredentials();
        Http::fake();
        $user = World::user('Budi');
        World::household($user);

        $this->web($user)->get('/settings/integrations/google/callback?state=apa-saja&code=abc')->assertSessionHasErrors('google');
        $this->withSession($this->oauthSession($user->id));
        $this->web($user)->get('/settings/integrations/google/callback?code=abc')->assertSessionHasErrors('google');

        Http::assertNothingSent();
        $this->assertSame(0, IntegrationConnection::query()->count());
    }

    public function test_callback_dengan_sesi_milik_pengguna_lain_atau_kedaluwarsa_ditolak(): void
    {
        $this->withGoogleCredentials();
        Http::fake();
        $user = World::user('Budi');
        World::household($user);
        $other = World::user('Lain');

        $this->withSession($this->oauthSession($other->id));
        $this->web($user)->get('/settings/integrations/google/callback?state=state-benar-1234567890&code=abc')->assertSessionHasErrors('google');

        $this->withSession($this->oauthSession($user->id, ageSeconds: 700));
        $this->web($user)->get('/settings/integrations/google/callback?state=state-benar-1234567890&code=abc')->assertSessionHasErrors('google');

        Http::assertNothingSent();
        $this->assertSame(0, IntegrationConnection::query()->count());
    }

    public function test_callback_sukses_menyimpan_token_terenkripsi_dan_sekali_pakai(): void
    {
        $this->withGoogleCredentials();
        Http::fake(['oauth2.googleapis.com/token' => Http::response($this->tokenResponse())]);
        $user = World::user('Budi');
        World::household($user);

        $this->withSession($this->oauthSession($user->id));
        $this->web($user)->get('/settings/integrations/google/callback?state=state-benar-1234567890&code=kode-otorisasi')
            ->assertRedirect(route('settings.integrations'))->assertSessionHas('status');

        Http::assertSent(function (Request $request) {
            return $request->url() === GoogleCredentials::TOKEN_URL
                && $request['grant_type'] === 'authorization_code' && $request['code'] === 'kode-otorisasi'
                && $request['code_verifier'] === 'verifier-abc' && $request['client_secret'] === 'test-client-secret';
        });

        $connection = IntegrationConnection::query()->firstOrFail();
        $this->assertSame('ya29.akses-baru', $connection->access_token);
        $this->assertSame('refresh-baru', $connection->refresh_token);
        $this->assertCount(3, $connection->scopes);
        $this->assertTrue($connection->expires_at->isFuture());

        $raw = DB::table('integration_connections')->first();
        $this->assertStringNotContainsString('ya29.akses-baru', (string) $raw->access_token);
        $this->assertStringNotContainsString('refresh-baru', (string) $raw->refresh_token);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'integration.connected')->exists());
        $this->assertStringNotContainsString('ya29', (string) DB::table('audit_logs')->where('action', 'integration.connected')->value('metadata'));

        // Pemutaran ulang callback yang sama ditolak (state sekali pakai).
        Http::fake();
        $this->web($user)->get('/settings/integrations/google/callback?state=state-benar-1234567890&code=kode-otorisasi')->assertSessionHasErrors('google');
        $this->assertSame(1, IntegrationConnection::query()->count());
    }

    public function test_hubungkan_ulang_menggantikan_koneksi_lama_dan_mempertahankan_refresh_token(): void
    {
        $this->withGoogleCredentials();
        $user = World::user('Budi');
        World::household($user);
        $old = $this->connection($user);
        Http::fake(['oauth2.googleapis.com/token' => Http::response($this->tokenResponse(['refresh_token' => null]))]);

        $this->withSession($this->oauthSession($user->id));
        $this->web($user)->get('/settings/integrations/google/callback?state=state-benar-1234567890&code=x');

        $this->assertNotNull($old->refresh()->revoked_at);
        $this->assertNull($old->access_token);
        $active = IntegrationConnection::query()->whereNull('revoked_at')->firstOrFail();
        $this->assertSame('refresh-1', $active->refresh_token);
        $this->assertSame(2, IntegrationConnection::query()->count());
    }

    public function test_penukaran_kode_gagal_tidak_menyimpan_koneksi(): void
    {
        $this->withGoogleCredentials();
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        $user = World::user('Budi');
        World::household($user);

        $this->withSession($this->oauthSession($user->id));
        $this->web($user)->get('/settings/integrations/google/callback?state=state-benar-1234567890&code=x')->assertSessionHasErrors('google');

        $this->assertSame(0, IntegrationConnection::query()->count());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'integration.connect_failed')->exists());
    }

    public function test_pengguna_membatalkan_otorisasi_di_google(): void
    {
        $this->withGoogleCredentials();
        Http::fake();
        $user = World::user('Budi');
        World::household($user);

        $this->withSession($this->oauthSession($user->id));
        $this->web($user)->get('/settings/integrations/google/callback?error=access_denied&state=state-benar-1234567890')->assertSessionHasErrors('google');
        Http::assertNothingSent();
    }

    public function test_putuskan_koneksi_mencabut_token_di_google_dan_menghapusnya_lokal(): void
    {
        $this->withGoogleCredentials();
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response('', 200)]);
        $user = World::user('Budi');
        World::household($user);
        $connection = $this->connection($user);

        $this->web($user)->delete('/settings/integrations/google')->assertRedirect(route('settings.integrations'));

        Http::assertSent(fn (Request $r) => $r->url() === GoogleCredentials::REVOKE_URL && $r['token'] === 'refresh-1');
        $connection->refresh();
        $this->assertNotNull($connection->revoked_at);
        $this->assertNull($connection->access_token);
        $this->assertNull($connection->refresh_token);
    }

    public function test_putuskan_koneksi_tetap_berhasil_walau_google_tidak_dapat_dihubungi(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $user = World::user('Budi');
        World::household($user);
        $connection = $this->connection($user);

        $this->web($user)->delete('/settings/integrations/google')->assertRedirect();

        $this->assertNotNull($connection->refresh()->revoked_at);
    }

    public function test_peran_external_tidak_dapat_mengelola_integrasi(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $external = World::member($household, $owner, 'external', 'Luar');

        $this->web($external)->get('/settings/integrations')->assertForbidden();
        $this->web($external)->post('/settings/integrations/google/connect')->assertForbidden();
        $this->web($external)->delete('/settings/integrations/google')->assertForbidden();
    }

    public function test_koneksi_milik_pengguna_lain_tidak_terlihat_atau_terputus(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $member = World::member($household, $owner, 'member', 'Anggota');
        Http::fake();
        $this->connection($owner);

        $this->web($member)->get('/settings/integrations')->assertOk()->assertDontSee('Terhubung')->assertSee('Hubungkan akun Google');
        $this->web($member)->delete('/settings/integrations/google');
        $this->assertNull(IntegrationConnection::query()->firstOrFail()->revoked_at);
    }

    public function test_status_terhubung_dan_scope_ditampilkan(): void
    {
        $user = World::user('Budi');
        World::household($user);
        $this->connection($user);

        $this->web($user)->get('/settings/integrations')->assertOk()->assertSee('Terhubung')->assertSee('calendar.events')->assertSee('Putuskan koneksi');
    }

    // ---- Penyegaran token ----

    public function test_token_kedaluwarsa_disegarkan_dengan_refresh_token(): void
    {
        $this->withGoogleCredentials();
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'akses-segar', 'expires_in' => 3600])]);
        $user = World::user('Budi');
        $connection = $this->connection($user, ['expires_at' => now()->subMinute()]);

        $token = app(TokenManager::class)->accessToken($user->id);

        $this->assertSame('akses-segar', $token);
        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'refresh-1');
        $connection->refresh();
        $this->assertSame('akses-segar', $connection->access_token);
        $this->assertSame('refresh-1', $connection->refresh_token);
        $this->assertTrue($connection->expires_at->isFuture());
    }

    public function test_token_masih_berlaku_tidak_disegarkan(): void
    {
        Http::fake();
        $user = World::user('Budi');
        $this->connection($user);

        $this->assertSame('access-1', app(TokenManager::class)->accessToken($user->id));
        Http::assertNothingSent();
    }

    public function test_refresh_invalid_grant_mencabut_koneksi_dan_meminta_hubungkan_ulang(): void
    {
        $this->withGoogleCredentials();
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        $user = World::user('Budi');
        $connection = $this->connection($user, ['expires_at' => now()->subMinute()]);

        try {
            app(TokenManager::class)->accessToken($user->id);
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertTrue($e->reconnectRequired);
        }
        $this->assertNotNull($connection->refresh()->revoked_at);
        $this->assertNull($connection->refresh_token);
    }

    public function test_refresh_gagal_sementara_tidak_mencabut_koneksi(): void
    {
        $this->withGoogleCredentials();
        Http::fake(['oauth2.googleapis.com/token' => Http::response('', 503)]);
        $user = World::user('Budi');
        $connection = $this->connection($user, ['expires_at' => now()->subMinute()]);

        try {
            app(TokenManager::class)->accessToken($user->id);
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertFalse($e->reconnectRequired);
            $this->assertSame(503, $e->status);
        }
        $this->assertNull($connection->refresh()->revoked_at);
    }

    public function test_tanpa_refresh_token_dan_token_kedaluwarsa_koneksi_dicabut(): void
    {
        Http::fake();
        $user = World::user('Budi');
        $connection = $this->connection($user, ['expires_at' => now()->subMinute(), 'refresh_token' => null]);

        $this->expectException(GoogleApiException::class);
        try {
            app(TokenManager::class)->accessToken($user->id);
        } finally {
            $this->assertNotNull($connection->refresh()->revoked_at);
            Http::assertNothingSent();
        }
    }

    public function test_tanpa_koneksi_meminta_hubungkan(): void
    {
        $user = World::user('Budi');

        try {
            app(TokenManager::class)->accessToken($user->id);
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertTrue($e->reconnectRequired);
        }
    }

    // ---- Siklus hidup data ----

    public function test_ekspor_data_pribadi_tanpa_token_dan_anonimisasi_menghapus_koneksi(): void
    {
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response('', 200)]);
        $user = World::user('Budi');
        World::household($user);
        $this->connection($user);

        $export = app(AccountLifecycle::class)->export($user);
        $this->assertSame('google', $export['reporting']['integrations'][0]['provider']);
        $this->assertStringNotContainsString('access-1', json_encode($export));
        $this->assertStringNotContainsString('refresh-1', json_encode($export));

        app(AccountLifecycle::class)->anonymize($user->refresh());
        $this->assertSame(0, IntegrationConnection::query()->where('user_id', $user->id)->count());
        Http::assertSent(fn (Request $r) => $r->url() === GoogleCredentials::REVOKE_URL);
    }

    public function test_token_tidak_ikut_terserialisasi(): void
    {
        $user = World::user('Budi');
        $connection = $this->connection($user);

        $this->assertArrayNotHasKey('access_token', $connection->toArray());
        $this->assertArrayNotHasKey('refresh_token', $connection->toArray());
    }
}
