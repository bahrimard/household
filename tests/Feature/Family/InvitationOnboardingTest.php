<?php

declare(strict_types=1);

namespace Tests\Feature\Family;

use App\Modules\Family\Application\InvitationService;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Mail\HouseholdInvitationMail;
use App\Modules\Family\Models\Household;
use App\Modules\Family\Models\RelationshipType;
use App\Modules\Identity\Application\Mfa\Totp;
use App\Modules\Identity\Application\Mfa\TwoFactorService;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** Penerima undangan mendaftar atau masuk langsung dari tautan dan otomatis bergabung (tanpa verifikasi email dan tombol terima terpisah). */
final class InvitationOnboardingTest extends FeatureTestCase
{
    /** @return array{0: User, 1: Household, 2: string} */
    private function ownerInvites(string $email = 'baru@example.test', array $relationship = []): array
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner, ['name' => 'Keluarga Seamless']);
        [, $token] = app(InvitationService::class)->invite($household->id, $owner->id, 'owner', $email, 'member', $relationship);

        return [$owner, $household, $token];
    }

    /** @return array<string, string> */
    private function form(string $token, array $extra = []): array
    {
        return $extra + ['invitation' => $token, 'name' => 'Siti Baru', 'password' => 'Rahasia-Aman-123', 'password_confirmation' => 'Rahasia-Aman-123'];
    }

    public function test_halaman_tautan_menampilkan_formulir_daftar_untuk_email_baru_dan_masuk_untuk_email_terdaftar(): void
    {
        [, , $token] = $this->ownerInvites('baru@example.test');
        $this->get("/invitations/$token")->assertOk()
            ->assertSee('Buat akun dan gabung')->assertSee('Keluarga Seamless')->assertSee('baru@example.test')
            ->assertDontSee('Masuk dan gabung');

        [, , $token2] = $this->ownerInvites('ada@example.test');
        World::user('Sudah Ada', 'ada@example.test');
        $this->get("/invitations/$token2")->assertOk()->assertSee('Masuk dan gabung')->assertDontSee('Buat akun dan gabung');
    }

    public function test_daftar_lewat_undangan_pemilik_langsung_terverifikasi_masuk_dan_anggota(): void
    {
        [, $household, $token] = $this->ownerInvites();

        $this->post('/register', $this->form($token, ['email' => 'penyusup@example.test']))
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $user = User::query()->where('email', 'baru@example.test')->firstOrFail();
        $this->assertNull(User::query()->where('email', 'penyusup@example.test')->first(), 'email dari formulir diabaikan; email berasal dari undangan');
        $this->assertNotNull($user->email_verified_at, 'terverifikasi lewat tautan undangan');
        $this->assertAuthenticatedAs($user);
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($user->id, $household->id));
        $this->assertSame('accepted', DB::table('household_invitations')->where('household_id', $household->id)->value('status'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'auth.registered_via_invitation')->where('user_id', $user->id)->count());

        // Langsung bisa membuka halaman terlindungi (tanpa halaman verifikasi) dan rumah tangga aktif sudah terpilih.
        $this->get('/household')->assertOk()->assertSee('Keluarga Seamless');
    }

    public function test_formulir_undangan_tidak_menanyakan_nama_dan_nama_diambil_dari_email(): void
    {
        [, $household, $token] = $this->ownerInvites('budi.santoso@example.test');

        $this->get("/invitations/$token")->assertOk()->assertDontSee('Nama lengkap')->assertSee('Buat kata sandi');

        $this->post('/register', ['invitation' => $token, 'password' => 'Rahasia-Aman-123', 'password_confirmation' => 'Rahasia-Aman-123'])
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $user = User::query()->where('email', 'budi.santoso@example.test')->firstOrFail();
        $this->assertSame('Budi Santoso', $user->name, 'nama awal dari email, bisa diubah di profil');
        $this->assertDatabaseHas('persons', ['full_name' => 'Budi Santoso']);
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($user->id, $household->id));

        $this->put('/settings/account', ['name' => 'Budi Santoso Putra', 'locale' => 'id', 'timezone' => 'Asia/Jakarta'])->assertSessionHasNoErrors();
        $this->assertSame('Budi Santoso Putra', $user->fresh()->name);
    }

    public function test_undangan_dari_admin_membuat_akun_terverifikasi_tetapi_menunggu_persetujuan(): void
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $admin = World::member($household, $owner, 'admin');
        [, $token] = app(InvitationService::class)->invite($household->id, $admin->id, 'admin', 'tamu@example.test', 'member');

        $this->post('/register', $this->form($token))->assertRedirect(route('dashboard'));

        $user = User::query()->where('email', 'tamu@example.test')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull(app(MembershipLookup::class)->roleKeyFor($user->id, $household->id), 'belum anggota sebelum disetujui pengelola');
        $this->assertSame('awaiting_approval', DB::table('household_invitations')->where('household_id', $household->id)->value('status'));
    }

    public function test_relasi_usulan_dibuat_hanya_bila_dikonfirmasi_saat_daftar(): void
    {
        $owner = World::user('Pemilik');
        Mail::fake();
        $household = World::household($owner);
        $spouse = (string) RelationshipType::query()->where('key', 'spouse')->whereNull('household_id')->value('id');
        $rel = ['relationship_type_id' => $spouse, 'relationship_person_id' => World::personId($owner), 'relationship_as' => 'from'];
        $svc = app(InvitationService::class);

        [, $yes] = $svc->invite($household->id, $owner->id, 'owner', 'ya@example.test', 'member', $rel);
        $this->get("/invitations/$yes")->assertSee('Saya mengonfirmasi relasi ini');
        $this->post('/register', $this->form($yes, ['confirm_relationship' => '1']))->assertRedirect(route('dashboard'));
        $this->assertSame(1, DB::table('relationships')->where('status', 'active')->count());

        app('auth')->forgetGuards();
        $this->flushSession();
        [, $no] = $svc->invite($household->id, $owner->id, 'owner', 'tidak@example.test', 'member', $rel);
        $this->post('/register', $this->form($no, ['name' => 'Tanpa Relasi']))->assertRedirect(route('dashboard'));
        $this->assertSame(1, DB::table('relationships')->where('status', 'active')->count(), 'tanpa konfirmasi tidak ada relasi baru');
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor((string) User::query()->where('email', 'tidak@example.test')->value('id'), $household->id));
    }

    /** @return array<string, array{string}> */
    public static function badTokens(): array
    {
        return [
            'tidak dikenal' => [str_repeat('a', 48)],
            'terlalu pendek' => ['abc'],
            'berisi simbol' => [str_repeat('a', 47).'!'],
        ];
    }

    #[DataProvider('badTokens')]
    public function test_token_undangan_tidak_sah_ditolak_dan_tidak_membuat_akun_terverifikasi(string $token): void
    {
        $this->post('/register', $this->form($token, ['email' => 'siapa@example.test']))->assertSessionHasErrors('invitation');

        $this->assertNull(User::query()->where('email', 'siapa@example.test')->first());
        $this->assertGuest();
    }

    public function test_undangan_dicabut_kedaluwarsa_atau_sudah_dipakai_tidak_bisa_dipakai_mendaftar(): void
    {
        [$owner, $household, $revoked] = $this->ownerInvites('cabut@example.test');
        $invId = (string) DB::table('household_invitations')->where('email', 'cabut@example.test')->value('id');
        app(InvitationService::class)->revoke($household->id, $invId, $owner->id);
        $this->post('/register', $this->form($revoked))->assertSessionHasErrors('invitation');

        [, , $used] = $this->ownerInvites('pakai@example.test');
        $this->post('/register', $this->form($used))->assertRedirect(route('dashboard'));
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->post('/register', $this->form($used, ['name' => 'Kedua']))->assertSessionHasErrors('invitation');
        $this->assertSame(1, User::query()->where('email', 'pakai@example.test')->count());

        [, , $late] = $this->ownerInvites('telat@example.test');
        $this->travel(8)->days();
        $this->post('/register', $this->form($late))->assertSessionHasErrors('invitation');
        $this->assertNull(User::query()->where('email', 'telat@example.test')->first());
    }

    public function test_daftar_lewat_undangan_untuk_email_yang_sudah_punya_akun_ditolak(): void
    {
        [, $household, $token] = $this->ownerInvites('ada@example.test');
        $existing = World::user('Sudah Ada', 'ada@example.test');

        $this->post('/register', $this->form($token))->assertSessionHasErrors('email');

        $this->assertSame(1, User::query()->where('email', 'ada@example.test')->count());
        $this->assertNull(app(MembershipLookup::class)->roleKeyFor($existing->id, $household->id), 'tidak ada yang bergabung tanpa kata sandi');
        $this->assertGuest();
    }

    public function test_pendaftaran_biasa_tanpa_undangan_tetap_wajib_verifikasi_email(): void
    {
        $this->post('/register', ['name' => 'Biasa', 'email' => 'biasa@example.test', 'password' => 'Rahasia-Aman-123', 'password_confirmation' => 'Rahasia-Aman-123'])
            ->assertRedirect(route('verification.notice'));

        $this->assertNull(User::query()->where('email', 'biasa@example.test')->value('email_verified_at'));
    }

    public function test_masuk_lewat_undangan_langsung_bergabung(): void
    {
        [, $household, $token] = $this->ownerInvites('ada@example.test');
        $user = World::user('Sudah Ada', 'ada@example.test');

        $this->post('/login', ['email' => 'ada@example.test', 'password' => 'Rahasia-Aman-123', 'invitation' => $token])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($user->id, $household->id));
    }

    public function test_masuk_dengan_kata_sandi_salah_tidak_bergabung(): void
    {
        [, $household, $token] = $this->ownerInvites('ada@example.test');
        $user = World::user('Sudah Ada', 'ada@example.test');

        $this->post('/login', ['email' => 'ada@example.test', 'password' => 'salah-total', 'invitation' => $token])->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertNull(app(MembershipLookup::class)->roleKeyFor($user->id, $household->id));
    }

    public function test_masuk_dengan_akun_lain_memakai_tautan_orang_lain_tidak_bergabung_dan_tidak_error(): void
    {
        [, $household, $token] = $this->ownerInvites('korban@example.test');
        $penyusup = World::user('Penyusup', 'penyusup@example.test');

        $response = $this->post('/login', ['email' => 'penyusup@example.test', 'password' => 'Rahasia-Aman-123', 'invitation' => $token]);

        $response->assertRedirect()->assertSessionHas('status');
        $this->assertAuthenticatedAs($penyusup);
        $this->assertNull(app(MembershipLookup::class)->roleKeyFor($penyusup->id, $household->id));
        $this->assertSame('pending', DB::table('household_invitations')->where('email', 'korban@example.test')->value('status'), 'undangan korban tetap utuh');
    }

    public function test_masuk_dengan_mfa_membawa_undangan_sampai_tantangan_selesai(): void
    {
        [, $household, $token] = $this->ownerInvites('mfa@example.test');
        $user = World::user('Pakai MFA', 'mfa@example.test');
        $service = app(TwoFactorService::class);
        $secret = $service->begin($user);
        $codes = $service->confirm($user->refresh(), Totp::code($secret));

        $this->post('/login', ['email' => 'mfa@example.test', 'password' => 'Rahasia-Aman-123', 'invitation' => $token])->assertRedirect(route('two-factor.challenge'));
        $this->assertNull(app(MembershipLookup::class)->roleKeyFor($user->id, $household->id), 'belum bergabung sebelum MFA lulus');

        $this->post('/two-factor', ['code' => $codes[0]])->assertRedirect(route('dashboard'));
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($user->id, $household->id));
    }

    public function test_pengundang_mendapat_tautan_yang_dapat_disalin_dan_tautan_itu_berfungsi(): void
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner);

        $response = $this->actingAs($owner)->post('/household/invitations', ['email' => 'wa@example.test', 'role_key' => 'member']);
        $response->assertSessionHas('invitation_link');
        Mail::assertSent(HouseholdInvitationMail::class);

        $link = (string) session('invitation_link');
        $this->assertMatchesRegularExpression('#/invitations/[A-Za-z0-9]{48}$#', $link);
        $this->get('/household')->assertOk()->assertSee($link, false)->assertSee('Salin tautan');

        app('auth')->forgetGuards();
        $this->flushSession();
        $this->flushSession();
        $this->get($link)->assertOk()->assertSee('Buat akun dan gabung');
        $this->assertSame('pending', DB::table('household_invitations')->where('household_id', $household->id)->value('status'));
    }

    public function test_tautan_tidak_tampil_lagi_setelah_dimuat_ulang_dan_tidak_untuk_anggota_biasa(): void
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $member = World::member($household, $owner, 'member');

        $this->actingAs($owner)->post('/household/invitations', ['email' => 'wa@example.test', 'role_key' => 'member'])->assertSessionHas('invitation_link');
        $this->actingAs($owner)->get('/household')->assertSee('Salin tautan');
        $this->actingAs($owner)->get('/household')->assertDontSee('Salin tautan');

        $this->actingAs($member)->post('/household/invitations', ['email' => 'x@example.test', 'role_key' => 'member'])->assertForbidden();
    }
}
