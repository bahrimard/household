<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Modules\Family\Application\InvitationService;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Models\Household;
use App\Modules\Family\Models\RelationshipType;
use App\Modules\Identity\Application\DisplayName;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** Masuk, daftar, dan bergabung ke rumah tangga dengan Google tanpa formulir (Google dipalsukan lewat Http::fake). */
final class GoogleSignInTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_id' => 'test-client', 'services.google.client_secret' => 'test-secret', 'services.google.redirect' => null]);
    }

    /** @param  array<string, mixed>  $profile */
    private function fakeGoogle(array $profile): void
    {
        // Mulai dari klien HTTP baru agar tiruan dari panggilan sebelumnya dalam tes yang sama tidak lebih dulu cocok.
        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstance(Factory::class);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok']),
            'openidconnect.googleapis.com/*' => Http::response($profile + ['email_verified' => true]),
        ]);
    }

    /**
     * Menjalankan alur penuh: klik tombol Google lalu callback dengan state yang sah.
     *
     * @param  array<string, string>  $query  parameter tombol (mis. invitation, confirm_relationship)
     */
    private function signIn(array $profile, array $query = []): TestResponse
    {
        $this->fakeGoogle($profile);
        $this->get('/auth/google'.($query === [] ? '' : '?'.http_build_query($query)))->assertRedirect();

        return $this->get('/auth/google/callback?'.http_build_query(['code' => 'kode', 'state' => session('google_oauth_state')]));
    }

    /** @return array{0: Household, 1: string} */
    private function invitation(string $email, string $inviterRole = 'owner', array $relationship = []): array
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner, ['name' => 'Keluarga Google']);
        $inviter = $inviterRole === 'owner' ? $owner : World::member($household, $owner, $inviterRole);
        [, $token] = app(InvitationService::class)->invite($household->id, $inviter->id, $inviterRole, $email, 'member', $relationship);

        return [$household, $token];
    }

    private function profile(string $email = 'siti@example.test', string $name = 'Siti Google'): array
    {
        return ['sub' => 'google-'.md5($email), 'email' => $email, 'name' => $name];
    }

    public function test_tombol_google_tampil_di_masuk_dan_daftar_hanya_bila_kredensial_terisi(): void
    {
        $this->get('/login')->assertOk()->assertSee('Masuk dengan Google');
        $this->get('/register')->assertOk()->assertSee('Daftar dengan Google');

        config(['services.google.client_secret' => '']);
        $this->get('/login')->assertOk()->assertDontSee('Masuk dengan Google');
        $this->get('/register')->assertOk()->assertDontSee('Daftar dengan Google');
        $this->get('/auth/google')->assertNotFound();
    }

    public function test_klik_google_mengarah_ke_google_dengan_state(): void
    {
        $response = $this->get('/auth/google')->assertRedirect();
        $url = (string) $response->headers->get('Location');

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('test-client', $q['client_id']);
        $this->assertSame(session('google_oauth_state'), $q['state']);
        $this->assertSame(url('/auth/google/callback'), $q['redirect_uri']);
    }

    public function test_login_pertama_membuat_akun_terverifikasi_tanpa_formulir_dan_langsung_masuk(): void
    {
        Notification::fake();

        $this->signIn($this->profile())->assertRedirect(route('dashboard'));

        $user = User::query()->where('email', 'siti@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Siti Google', $user->name);
        $this->assertNull($user->password, 'tanpa kata sandi');
        $this->assertNotNull($user->email_verified_at, 'email sudah diverifikasi Google');
        $this->assertDatabaseHas('person_user_links', ['user_id' => $user->id]);
        $this->assertDatabaseHas('oauth_identities', ['user_id' => $user->id, 'provider' => 'google']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_google', 'user_id' => $user->id]);
        Notification::assertNothingSent();

        // Langsung bisa membuka halaman terlindungi tanpa halaman verifikasi email.
        $this->get('/')->assertOk()->assertSee('Selamat datang');
    }

    public function test_login_kedua_memakai_akun_yang_sama_dan_nama_yang_sudah_diubah_tidak_tertimpa(): void
    {
        $this->signIn($this->profile());
        $user = User::query()->where('email', 'siti@example.test')->firstOrFail();
        $user->forceFill(['name' => 'Nama Ubahan'])->save();
        app('auth')->forgetGuards();
        $this->flushSession();

        $this->signIn($this->profile(name: 'Nama Dari Google Lain'))->assertRedirect(route('dashboard'));

        $this->assertSame(1, User::query()->where('email', 'siti@example.test')->count());
        $this->assertSame('Nama Ubahan', $user->fresh()->name);
        $this->assertSame(1, DB::table('oauth_identities')->where('user_id', $user->id)->count());
    }

    public function test_akun_yang_sudah_ada_ditautkan_lewat_email_terverifikasi_google(): void
    {
        $existing = World::user('Sudah Ada', 'ada@example.test');
        $existing->forceFill(['email_verified_at' => null])->save();

        $this->signIn($this->profile('ADA@example.test', 'Nama Google'))->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($existing);
        $this->assertSame('Sudah Ada', $existing->fresh()->name, 'akun lama tidak diubah');
        $this->assertNotNull($existing->fresh()->email_verified_at);
        $this->assertSame(1, User::query()->where('email', 'ada@example.test')->count());
    }

    public function test_email_google_belum_terverifikasi_ditolak_dan_tidak_membuat_akun(): void
    {
        $this->signIn($this->profile() + ['email_verified' => false])->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertNull(User::query()->where('email', 'siti@example.test')->first());
    }

    public function test_state_tidak_cocok_atau_dibatalkan_ditolak(): void
    {
        $this->fakeGoogle($this->profile());
        $this->get('/auth/google');
        $this->get('/auth/google/callback?code=x&state=salah')->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->get('/auth/google');
        $this->get('/auth/google/callback?error=access_denied&state='.session('google_oauth_state'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNull(User::query()->where('email', 'siti@example.test')->first());
    }

    public function test_akun_tidak_aktif_ditolak(): void
    {
        $user = World::user('Dibekukan', 'beku@example.test');
        $user->forceFill(['status' => 'suspended'])->save();

        $this->signIn($this->profile('beku@example.test'))->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_undangan_halaman_menampilkan_google_sebagai_jalur_utama_tanpa_formulir_nama(): void
    {
        [, $token] = $this->invitation('baru@example.test');

        $this->get("/invitations/$token")->assertOk()
            ->assertSee('Gabung dengan Google')->assertSee('Keluarga Google')->assertSee('baru@example.test')
            ->assertDontSee('Nama lengkap');

        config(['services.google.client_id' => '']);
        $this->get("/invitations/$token")->assertOk()->assertDontSee('Gabung dengan Google')->assertSee('Buat akun dan gabung');
    }

    public function test_undangan_lewat_google_membuat_akun_dan_langsung_bergabung_tanpa_formulir(): void
    {
        [$household, $token] = $this->invitation('baru@example.test');

        $this->signIn($this->profile('baru@example.test', 'Budi Baru'), ['invitation' => $token])
            ->assertRedirect(route('dashboard'))->assertSessionHas('status');

        $user = User::query()->where('email', 'baru@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Budi Baru', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($user->id, $household->id));
        $this->assertSame('accepted', DB::table('household_invitations')->where('household_id', $household->id)->value('status'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'auth.registered_via_invitation')->where('user_id', $user->id)->count());

        $this->get('/household')->assertOk()->assertSee('Keluarga Google');
    }

    public function test_undangan_lewat_google_untuk_akun_yang_sudah_ada_langsung_bergabung(): void
    {
        [$household, $token] = $this->invitation('ada@example.test');
        $existing = World::user('Sudah Ada', 'ada@example.test');

        $this->signIn($this->profile('ada@example.test'), ['invitation' => $token])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($existing);
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($existing->id, $household->id));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'auth.registered_via_invitation')->count(), 'bukan akun baru');
    }

    public function test_undangan_dari_admin_lewat_google_menunggu_persetujuan(): void
    {
        [$household, $token] = $this->invitation('tamu@example.test', 'admin');

        $this->signIn($this->profile('tamu@example.test'), ['invitation' => $token])->assertRedirect(route('dashboard'));

        $user = User::query()->where('email', 'tamu@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNull(app(MembershipLookup::class)->roleKeyFor($user->id, $household->id));
        $this->assertSame('awaiting_approval', DB::table('household_invitations')->where('household_id', $household->id)->where('email', 'tamu@example.test')->value('status'));
    }

    public function test_akun_google_dengan_email_lain_ditolak_tanpa_membuat_akun_atau_masuk(): void
    {
        [$household, $token] = $this->invitation('baru@example.test');

        $this->signIn($this->profile('penyusup@example.test'), ['invitation' => $token])
            ->assertRedirect(route('invitations.show', $token))->assertSessionHasErrors('google');

        $this->assertGuest();
        $this->assertNull(User::query()->where('email', 'penyusup@example.test')->first());
        $this->assertSame('pending', DB::table('household_invitations')->where('household_id', $household->id)->where('email', 'baru@example.test')->value('status'));
        $this->assertStringContainsString('berbeda dengan email undangan', (string) session('errors')->first('google'));
    }

    public function test_tombol_dengan_token_undangan_yang_tidak_dikenal_kembali_ke_halaman_undangan_tanpa_ke_google(): void
    {
        $token = str_repeat('a', 48);

        $this->get('/auth/google?invitation='.$token)->assertRedirect(route('invitations.show', $token));
        $this->assertNull(session('google_oauth_state'), 'tidak diteruskan ke Google');
    }

    #[DataProvider('malformedTokens')]
    public function test_token_undangan_berformat_salah_diabaikan_dan_menjadi_login_biasa(string $token): void
    {
        $response = $this->get('/auth/google?invitation='.urlencode($token))->assertRedirect();

        $this->assertStringStartsWith('https://accounts.google.com/', (string) $response->headers->get('Location'));
        $this->assertNotNull(session('google_oauth_state'));
        $this->assertNull(session('google_oauth_invitation'), 'token tidak disimpan');
    }

    /** @return array<string, array{string}> */
    public static function malformedTokens(): array
    {
        return ['pendek' => ['abc'], 'karakter aneh' => [str_repeat('a', 47).'!']];
    }

    public function test_undangan_yang_dicabut_sebelum_callback_tidak_membuat_akun(): void
    {
        [$household, $token] = $this->invitation('baru@example.test');
        $this->fakeGoogle($this->profile('baru@example.test'));
        $this->get('/auth/google?invitation='.$token)->assertRedirect();
        DB::table('household_invitations')->where('household_id', $household->id)->update(['status' => 'revoked']);

        $this->get('/auth/google/callback?'.http_build_query(['code' => 'kode', 'state' => session('google_oauth_state')]))
            ->assertRedirect(route('invitations.show', $token))->assertSessionHasErrors('invitation');

        $this->assertGuest();
        $this->assertNull(User::query()->where('email', 'baru@example.test')->first());
    }

    public function test_relasi_usulan_dibuat_hanya_bila_dikonfirmasi_lewat_google(): void
    {
        $owner = World::user('Pemilik');
        Mail::fake();
        $household = World::household($owner);
        $spouse = (string) RelationshipType::query()->where('key', 'spouse')->whereNull('household_id')->value('id');
        $rel = ['relationship_type_id' => $spouse, 'relationship_person_id' => World::personId($owner), 'relationship_as' => 'from'];
        $svc = app(InvitationService::class);

        [, $yes] = $svc->invite($household->id, $owner->id, 'owner', 'ya@example.test', 'member', $rel);
        $this->get("/invitations/$yes")->assertSee('Saya mengonfirmasi relasi ini');
        $this->signIn($this->profile('ya@example.test'), ['invitation' => $yes, 'confirm_relationship' => '1'])->assertRedirect(route('dashboard'));
        $this->assertSame(1, DB::table('relationships')->where('status', 'active')->count());

        app('auth')->forgetGuards();
        $this->flushSession();
        [, $no] = $svc->invite($household->id, $owner->id, 'owner', 'tidak@example.test', 'member', $rel);
        $this->signIn($this->profile('tidak@example.test'), ['invitation' => $no])->assertRedirect(route('dashboard'));
        $this->assertSame(1, DB::table('relationships')->where('status', 'active')->count(), 'tanpa konfirmasi tidak ada relasi baru');
    }

    public function test_akun_google_bisa_mengatur_kata_sandi_tanpa_kata_sandi_lama(): void
    {
        $this->signIn($this->profile());
        $user = User::query()->where('email', 'siti@example.test')->firstOrFail();

        $this->get('/settings/account')->assertOk()->assertSee('Atur kata sandi')->assertDontSee('Kata sandi saat ini');
        $this->put('/settings/account/password', ['password' => 'Rahasia-Aman-123', 'password_confirmation' => 'Rahasia-Aman-123'])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($user->fresh()->password);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_set', 'user_id' => $user->id]);

        // Setelah ada kata sandi, mengubahnya wajib kata sandi lama (perilaku semula).
        $this->put('/settings/account/password', ['password' => 'Rahasia-Baru-456', 'password_confirmation' => 'Rahasia-Baru-456'])
            ->assertSessionHasErrors('current_password');
    }

    public function test_akun_google_menghapus_akun_dengan_mengetik_email_bukan_kata_sandi(): void
    {
        $this->signIn($this->profile());
        $user = User::query()->where('email', 'siti@example.test')->firstOrFail();

        $this->get('/settings/account')->assertSee('Ketik email akun untuk konfirmasi');
        $this->post('/settings/account/delete', ['password' => 'email-lain@example.test'])->assertSessionHasErrors('password');
        $this->assertNull($user->fresh()->deletion_scheduled_at);

        $this->post('/settings/account/delete', ['password' => 'SITI@example.test'])->assertSessionHasNoErrors();
        $this->assertNotNull($user->fresh()->deletion_scheduled_at);
    }

    #[DataProvider('emails')]
    public function test_nama_awal_dari_email(string $email, string $expected): void
    {
        $this->assertSame($expected, DisplayName::fromEmail($email));
    }

    /** @return array<string, array{string, string}> */
    public static function emails(): array
    {
        return [
            'titik' => ['budi.santoso@example.test', 'Budi Santoso'],
            'garis bawah dan angka' => ['siti_aminah99@example.test', 'Siti Aminah99'],
            'sub-alamat' => ['ani+keluarga@example.test', 'Ani'],
            'huruf besar' => ['DEWI@example.test', 'Dewi'],
            'hanya simbol' => ['...@example.test', 'Anggota Baru'],
        ];
    }
}
