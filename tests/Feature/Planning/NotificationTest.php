<?php

declare(strict_types=1);

namespace Tests\Feature\Planning;

use App\Modules\Planning\Contracts\Notifier;
use App\Modules\Planning\Models\AppNotification;
use Illuminate\Support\Str;
use Tests\Support\World;

final class NotificationTest extends PlanningTestCase
{
    private function notify(string $userId, string $title = 'Halo', ?string $url = null): AppNotification
    {
        app(Notifier::class)->notify($userId, 'test.type', $title, 'isi notifikasi', ['k' => 'v'], $this->household->id, $url);

        return AppNotification::query()->where('user_id', $userId)->latest('created_at')->latest('id')->firstOrFail();
    }

    public function test_notifier_menyimpan_notifikasi_lengkap(): void
    {
        $n = $this->notify($this->owner->id, 'Judul', '/calendar');

        $this->assertSame('test.type', $n->type);
        $this->assertSame(['k' => 'v'], $n->data);
        $this->assertSame($this->household->id, $n->household_id);
        $this->assertNull($n->read_at);
    }

    public function test_notifier_mengabaikan_pengguna_tidak_aktif_atau_tidak_ada(): void
    {
        $suspended = World::user('Dibekukan');
        \DB::table('users')->where('id', $suspended->id)->update(['status' => 'suspended']);

        app(Notifier::class)->notify($suspended->id, 't', 'x', 'y');
        app(Notifier::class)->notify((string) Str::uuid(), 't', 'x', 'y');

        $this->assertSame(0, AppNotification::query()->count());
    }

    public function test_halaman_notifikasi_hanya_menampilkan_milik_sendiri(): void
    {
        $other = World::member($this->household, $this->owner, 'member', 'Rani');
        $this->notify($this->owner->id, 'Untuk Pemilik');
        $this->notify($other->id, 'Rahasia Rani');

        $this->actingAs($this->owner)->get('/notifications')->assertOk()->assertSee('Untuk Pemilik')->assertDontSee('Rahasia Rani');
    }

    public function test_pengguna_lain_tidak_dapat_membaca_atau_menandai_notifikasi_orang_lain(): void
    {
        $other = World::member($this->household, $this->owner, 'member', 'Rani');
        $mine = $this->notify($this->owner->id, 'Milikku');

        $this->actingAs($other)->post("/notifications/{$mine->id}/read")->assertNotFound();
        $this->assertNull($mine->refresh()->read_at);

        $this->actingAs($other)->post('/notifications/read-all')->assertRedirect();
        $this->assertNull($mine->refresh()->read_at, 'read-all hanya menyentuh milik sendiri');

        $this->actingAs($this->owner)->post("/notifications/{$mine->id}/read")->assertRedirect();
        $this->assertNotNull($mine->refresh()->read_at);
    }

    public function test_tandai_semua_dibaca_dan_penghitung_belum_dibaca(): void
    {
        $this->notify($this->owner->id, 'A');
        $this->notify($this->owner->id, 'B');

        $this->actingAs($this->owner)->get('/')->assertOk()->assertSee('aria-label="2 belum dibaca"', false);

        $this->actingAs($this->owner)->post('/notifications/read-all');
        $this->actingAs($this->owner)->get('/')->assertDontSee('belum dibaca"', false);
        $this->actingAs($this->owner)->get('/notifications?unread=1')->assertOk()->assertSee('Tidak ada notifikasi');
    }

    public function test_url_notifikasi_eksternal_tidak_dijadikan_tautan_atau_pengalihan(): void
    {
        $evil = $this->notify($this->owner->id, 'Phising', 'https://evil.example/login');
        $js = $this->notify($this->owner->id, 'Skrip', 'javascript:alert(1)');
        $proto = $this->notify($this->owner->id, 'Skema relatif', '//evil.example');
        $ok = $this->notify($this->owner->id, 'Aman', '/calendar');

        $this->assertNull($evil->safeUrl());
        $this->assertNull($js->safeUrl());
        $this->assertNull($proto->safeUrl());
        $this->assertSame('/calendar', $ok->safeUrl());

        $this->actingAs($this->owner)->post("/notifications/{$evil->id}/read", ['open' => 1])->assertRedirect()->assertSessionMissing('errors');
        $this->assertStringNotContainsString('evil.example', (string) $this->actingAs($this->owner)->post("/notifications/{$evil->id}/read", ['open' => 1])->headers->get('Location'));
        $this->actingAs($this->owner)->post("/notifications/{$ok->id}/read", ['open' => 1])->assertRedirect('/calendar');
    }

    public function test_isi_notifikasi_di_escape_pada_halaman(): void
    {
        $this->notify($this->owner->id, '<img src=x onerror=alert(1)>');

        $this->actingAs($this->owner)->get('/notifications')->assertDontSee('<img src=x', false)->assertSee('&lt;img', false);
    }

    public function test_notifikasi_membutuhkan_login(): void
    {
        $this->get('/notifications')->assertRedirect('/login');
    }
}
