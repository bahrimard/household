<?php

declare(strict_types=1);

namespace Tests\Feature\Family;

use App\Modules\Family\Application\InvitationService;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** Pemilik diberi tahu saat undangan dari admin sudah diterima dan menunggu persetujuannya. */
final class InvitationApprovalNotificationTest extends FeatureTestCase
{
    private const TYPE = 'family.invitation_awaiting_approval';

    /** @return list<object> */
    private function notified(): array
    {
        return DB::table('notifications')->where('type', self::TYPE)->get()->all();
    }

    public function test_pemilik_diberi_tahu_saat_undangan_admin_diterima_dan_isinya_aman(): void
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner, ['name' => 'Keluarga Notif']);
        $admin = World::member($household, $owner, 'admin');
        [, $token] = app(InvitationService::class)->invite($household->id, $admin->id, 'admin', 'tamu@example.test', 'member');

        $this->assertSame([], $this->notified(), 'belum ada notifikasi sebelum undangan diterima');

        $this->post('/register', ['invitation' => $token, 'name' => 'Siti Tamu', 'password' => 'Rahasia-Aman-123', 'password_confirmation' => 'Rahasia-Aman-123'])
            ->assertRedirect(route('dashboard'));

        $rows = $this->notified();
        $this->assertCount(1, $rows);
        $n = $rows[0];
        $this->assertSame($owner->id, $n->user_id);
        $this->assertSame($household->id, $n->household_id);
        $this->assertSame('/household', $n->url);
        $this->assertStringContainsString('Siti Tamu', $n->body);
        $this->assertStringContainsString('Keluarga Notif', $n->body);
        $this->assertStringNotContainsString('tamu@example.test', $n->body.$n->title.$n->data, 'tanpa email penerima');
        $this->assertStringNotContainsString($token, $n->body.$n->title.$n->data.$n->url, 'tanpa token undangan');
        $this->assertNull($n->read_at);
    }

    public function test_pengundang_dan_penerima_dan_non_pemilik_tidak_ikut_diberi_tahu(): void
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $admin = World::member($household, $owner, 'admin');
        $member = World::member($household, $owner, 'member');
        [, $token] = app(InvitationService::class)->invite($household->id, $admin->id, 'admin', 'tamu@example.test', 'member');
        $tamu = World::user('Tamu', 'tamu@example.test');

        app(InvitationService::class)->accept($token, $tamu->id, $tamu->email, false);

        $targets = array_map(fn ($r) => $r->user_id, $this->notified());
        $this->assertSame([$owner->id], $targets);
        $this->assertNotContains($admin->id, $targets);
        $this->assertNotContains($member->id, $targets);
        $this->assertNotContains($tamu->id, $targets);
    }

    public function test_semua_pemilik_diberi_tahu_bila_ada_lebih_dari_satu(): void
    {
        Mail::fake();
        $owner = World::user('Pemilik Satu');
        $household = World::household($owner);
        $second = World::member($household, $owner, 'owner');
        $admin = World::member($household, $owner, 'admin');
        $this->assertSame('owner', app(MembershipLookup::class)->roleKeyFor($second->id, $household->id));
        [, $token] = app(InvitationService::class)->invite($household->id, $admin->id, 'admin', 'tamu@example.test', 'member');
        $tamu = World::user('Tamu', 'tamu@example.test');

        app(InvitationService::class)->accept($token, $tamu->id, $tamu->email, false);

        $targets = array_map(fn ($r) => $r->user_id, $this->notified());
        sort($targets);
        $expected = [$owner->id, $second->id];
        sort($expected);
        $this->assertSame($expected, $targets);
    }

    public function test_undangan_dari_pemilik_langsung_disetujui_tanpa_notifikasi(): void
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        [, $token] = app(InvitationService::class)->invite($household->id, $owner->id, 'owner', 'tamu@example.test', 'member');
        $tamu = World::user('Tamu', 'tamu@example.test');

        $result = app(InvitationService::class)->accept($token, $tamu->id, $tamu->email, false);

        $this->assertSame('accepted', $result->status);
        $this->assertSame([], $this->notified());
    }

    public function test_kegagalan_notifikasi_tidak_menggagalkan_penerimaan_undangan(): void
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $admin = World::member($household, $owner, 'admin');
        [, $token] = app(InvitationService::class)->invite($household->id, $admin->id, 'admin', 'tamu@example.test', 'member');
        $tamu = World::user('Tamu', 'tamu@example.test');

        $this->app->bind(Notifier::class, fn () => new class implements Notifier
        {
            public function notify(string $userId, string $type, string $title, string $body, array $data = [], ?string $householdId = null, ?string $url = null): void
            {
                throw new \RuntimeException('layanan notifikasi mati');
            }
        });

        $result = app(InvitationService::class)->accept($token, $tamu->id, $tamu->email, false);

        $this->assertSame('awaiting_approval', $result->status, 'undangan tetap tercatat dan menunggu persetujuan');
        $this->assertSame('awaiting_approval', DB::table('household_invitations')->where('household_id', $household->id)->value('status'));
    }

    public function test_pemilik_melihat_notifikasi_di_halaman_notifikasi_dan_bisa_langsung_menyetujui(): void
    {
        Mail::fake();
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $admin = World::member($household, $owner, 'admin');
        [$inv, $token] = app(InvitationService::class)->invite($household->id, $admin->id, 'admin', 'tamu@example.test', 'member');
        $tamu = World::user('Tamu Nyata', 'tamu@example.test');
        app(InvitationService::class)->accept($token, $tamu->id, $tamu->email, false);

        $this->actingAs($owner)->get('/notifications')->assertOk()->assertSee('Undangan menunggu persetujuan Anda')->assertSee('Tamu Nyata');
        $this->actingAs($owner)->post(route('household.invitations.approve', $inv->id))->assertSessionHasNoErrors();
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($tamu->id, $household->id));
    }
}
