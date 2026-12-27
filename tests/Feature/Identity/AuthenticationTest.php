<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\AccountLifecycle;
use App\Modules\Identity\Application\Mfa\Totp;
use App\Modules\Identity\Application\Mfa\TwoFactorService;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class AuthenticationTest extends FeatureTestCase
{
    public function test_registrasi_membuat_user_person_dan_mengirim_email_verifikasi(): void
    {
        Notification::fake();

        $this->post('/register', [
            'name' => 'Siti Aminah', 'email' => 'Siti@Example.test',
            'password' => 'Rahasia-Aman-123', 'password_confirmation' => 'Rahasia-Aman-123',
        ])->assertRedirect(route('verification.notice'));

        $user = User::query()->where('email', 'siti@example.test')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertNotSame('Rahasia-Aman-123', $user->password, 'kata sandi harus di-hash');
        $this->assertDatabaseHas('person_user_links', ['user_id' => $user->id]);
        $this->assertDatabaseHas('persons', ['full_name' => 'Siti Aminah']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.registered', 'user_id' => $user->id]);
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_kata_sandi_lemah_ditolak(): void
    {
        $this->post('/register', ['name' => 'A', 'email' => 'a@example.test', 'password' => 'pendek', 'password_confirmation' => 'pendek'])
            ->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['email' => 'a@example.test']);
    }

    public function test_email_terdaftar_tidak_bisa_dipakai_dua_kali_tanpa_bocorkan_detail(): void
    {
        World::user('Pertama', 'dupe@example.test');

        $this->post('/register', ['name' => 'Kedua', 'email' => 'DUPE@example.test', 'password' => 'Rahasia-Aman-123', 'password_confirmation' => 'Rahasia-Aman-123'])
            ->assertSessionHasErrors('email');
        $this->assertSame(1, User::query()->where('email', 'dupe@example.test')->count());
    }

    public function test_login_berhasil_dan_salah_kata_sandi_generik(): void
    {
        $user = World::user('Budi', 'budi@example.test', 'Rahasia-Aman-123');

        $this->post('/login', ['email' => 'budi@example.test', 'password' => 'salah'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => 'tidak-ada@example.test', 'password' => 'salah'])->assertSessionHasErrors('email');

        $this->post('/login', ['email' => 'BUDI@example.test', 'password' => 'Rahasia-Aman-123'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_failed']);
    }

    public function test_login_dibatasi_setelah_lima_percobaan_gagal(): void
    {
        World::user('Budi', 'budi@example.test', 'Rahasia-Aman-123');
        RateLimiter::clear('budi@example.test|127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'budi@example.test', 'password' => 'salah']);
        }

        // Percobaan ke-6 ditolak walau kata sandi benar.
        $this->post('/login', ['email' => 'budi@example.test', 'password' => 'Rahasia-Aman-123'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_akun_tersuspensi_tidak_bisa_masuk(): void
    {
        $user = World::user('Budi', 'budi@example.test', 'Rahasia-Aman-123');
        $user->forceFill(['status' => 'suspended'])->save();

        $this->post('/login', ['email' => 'budi@example.test', 'password' => 'Rahasia-Aman-123'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_email_verifikasi_berbahasa_indonesia(): void
    {
        $user = World::user('Siti Aminah');

        $mail = (new VerifyEmail)->toMail($user);
        $html = (string) $mail->render();

        $this->assertSame('Verifikasi alamat email Anda', $mail->subject);
        $this->assertStringContainsString('Halo Siti Aminah', $html);
        $this->assertStringContainsString('Verifikasi email', $html);
        $this->assertStringContainsString('/email/verify/'.$user->id.'/', $html);
        foreach (['Verify Email Address', 'Regards', 'Hello!', 'All rights reserved', 'trouble clicking'] as $english) {
            $this->assertStringNotContainsString($english, $html);
        }
    }

    public function test_halaman_aplikasi_wajib_login_dan_email_terverifikasi(): void
    {
        $this->get('/')->assertRedirect('/login');

        $user = World::user('Belum Verifikasi');
        $user->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($user)->get('/')->assertRedirect(route('verification.notice'));
    }

    public function test_mfa_totp_alur_lengkap_dan_kode_pemulihan_sekali_pakai(): void
    {
        $user = World::user('Budi', 'budi@example.test', 'Rahasia-Aman-123');
        $service = app(TwoFactorService::class);

        $secret = $service->begin($user);
        $codes = $service->confirm($user->refresh(), Totp::code($secret));
        $this->assertCount(8, $codes);
        $this->assertTrue($user->refresh()->hasTwoFactorEnabled());
        $this->assertNotContains($codes[0], (array) DB::table('users')->where('id', $user->id)->value('two_factor_recovery_codes'), 'tidak tersimpan polos');

        // Login: kata sandi benar belum cukup.
        $this->post('/login', ['email' => 'budi@example.test', 'password' => 'Rahasia-Aman-123'])->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        $this->post('/two-factor', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/two-factor', ['code' => Totp::code($secret)])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);

        // Kode pemulihan hanya berlaku sekali.
        auth()->logout();
        $this->post('/login', ['email' => 'budi@example.test', 'password' => 'Rahasia-Aman-123']);
        $this->post('/two-factor', ['code' => $codes[0]])->assertRedirect(route('dashboard'));
        auth()->logout();
        $this->post('/login', ['email' => 'budi@example.test', 'password' => 'Rahasia-Aman-123']);
        $this->post('/two-factor', ['code' => $codes[0]])->assertSessionHasErrors('code');
    }

    public function test_token_api_per_perangkat_dan_dicabut_saat_logout(): void
    {
        World::user('Budi', 'budi@example.test', 'Rahasia-Aman-123');

        $res = $this->postJson('/api/v1/auth/token', ['email' => 'budi@example.test', 'password' => 'Rahasia-Aman-123', 'device_name' => 'Pixel 9'])
            ->assertCreated()->assertJsonStructure(['token', 'device_id', 'expires_at']);
        $token = $res->json('token');

        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('email', 'budi@example.test');
        $this->flushHeaders();
        app('auth')->forgetGuards(); // guard menyimpan user dari request sebelumnya dalam satu tes
        $this->getJson('/api/v1/me')->assertUnauthorized();

        $this->withToken($token)->deleteJson('/api/v1/auth/token')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_ekspor_dan_penghapusan_akun_menganonimkan_identitas(): void
    {
        $user = World::user('Budi Santoso', 'budi@example.test', 'Rahasia-Aman-123');
        $household = World::household($user);
        $lifecycle = app(AccountLifecycle::class);

        $export = $lifecycle->export($user);
        $this->assertSame('budi@example.test', $export['account']['email']);
        $this->assertArrayHasKey('family', $export, 'modul lain ikut dalam ekspor');

        $lifecycle->requestDeletion($user, 'Rahasia-Aman-123');
        $this->assertSame(0, $lifecycle->purgeDue(), 'belum lewat masa tenggang');

        $this->travel(31)->days();
        $this->assertSame(1, $lifecycle->purgeDue());

        $user->refresh();
        $this->assertSame('deleted', $user->status);
        $this->assertStringContainsString('deleted.invalid', $user->email);
        $this->assertDatabaseMissing('person_user_links', ['user_id' => $user->id]);
        $this->assertDatabaseHas('persons', ['full_name' => 'Anggota (akun dihapus)']);
        $this->assertDatabaseHas('households', ['id' => $household->id]);
    }
}
