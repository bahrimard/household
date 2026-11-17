<?php

declare(strict_types=1);

namespace Tests\Feature\Communication;

use App\Modules\Communication\Application\ConversationAccess;
use App\Modules\Communication\Application\ConversationService;
use App\Modules\Communication\Application\MessageService;
use App\Modules\Communication\Models\Conversation;
use App\Modules\Communication\Models\ConversationMember;
use App\Modules\Communication\Models\Message;
use App\Modules\Family\Application\MemberService;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Contracts\MediaLibrary;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Communication\Fakes\FakeMediaLibrary;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class ChatTest extends FeatureTestCase
{
    private User $owner;

    private User $member;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = World::user('Pemilik');
        $this->household = World::household($this->owner);
        $this->member = World::member($this->household, $this->owner, 'member', 'Anggota Satu');
    }

    private function householdConversation(?Household $household = null): Conversation
    {
        return Conversation::query()->where('household_id', ($household ?? $this->household)->id)->where('type', 'household')->firstOrFail();
    }

    private function messages(): MessageService
    {
        return app(MessageService::class);
    }

    private function removeFromHousehold(User $user, ?Household $household = null): void
    {
        $household ??= $this->household;
        $memberId = DB::table('household_members')->where('household_id', $household->id)->where('person_id', World::personId($user))->value('id');
        app(MemberService::class)->remove($household->id, (string) $memberId, $this->owner->id, 'owner');
    }

    public function test_percakapan_rumah_tangga_dibuat_otomatis_dengan_keanggotaan_eksplisit(): void
    {
        $conversation = $this->householdConversation();
        $this->assertSame('household', $conversation->type);

        $active = ConversationMember::query()->where('conversation_id', $conversation->id)->whereNull('left_at')->pluck('user_id')->all();
        $this->assertEqualsCanonicalizing([$this->owner->id, $this->member->id], $active);

        $late = World::member($this->household, $this->owner, 'member', 'Anggota Baru');
        $this->assertTrue(app(ConversationAccess::class)->allows($late->id, $conversation));
    }

    public function test_bukan_anggota_tidak_bisa_membaca_atau_mengirim(): void
    {
        $outsider = World::user('Orang Luar');
        $conversation = $this->householdConversation();

        $this->actingAs($outsider)->getJson("/chat/{$conversation->id}/messages")->assertStatus(409);

        // Orang luar yang sudah punya rumah tangga sendiri: percakapan bukan miliknya.
        World::household($outsider, ['name' => 'Rumah Lain']);
        app('auth')->forgetGuards();
        $this->actingAs($outsider)->getJson("/chat/{$conversation->id}/messages")->assertNotFound();
        $this->actingAs($outsider)->postJson("/chat/{$conversation->id}/messages", ['body' => 'halo'])->assertNotFound();
        $this->assertSame(0, Message::query()->count());

        // Pakai header rumah tangga lain: ditolak (bukan anggota).
        $this->actingAs($outsider)->withHeader('X-Household-Id', $this->household->id)->getJson("/chat/{$conversation->id}/messages")->assertForbidden();
    }

    public function test_anggota_rumah_tangga_yang_bukan_anggota_percakapan_ditolak_403(): void
    {
        $group = app(ConversationService::class)->createGroup($this->owner->id, $this->household->id, 'Rahasia', [$this->member->id]);
        $other = World::member($this->household, $this->owner, 'member', 'Bukan Anggota Grup');

        $this->actingAs($other)->getJson("/chat/{$group->id}/messages")->assertForbidden();
        $this->actingAs($other)->postJson("/chat/{$group->id}/messages", ['body' => 'nyelonong'])->assertForbidden();
        $this->assertSame(0, Message::query()->where('conversation_id', $group->id)->count());
    }

    public function test_pengguna_yang_dikeluarkan_kehilangan_akses_seketika(): void
    {
        $conversation = $this->householdConversation();
        $this->messages()->send($conversation, $this->owner->id, 'rahasia keluarga');

        $this->actingAs($this->member)->getJson("/chat/{$conversation->id}/messages")->assertOk()->assertJsonPath('messages.0.body', 'rahasia keluarga');

        $this->removeFromHousehold($this->member);
        app('auth')->forgetGuards();

        // Diperiksa saat BACA, lewat layanan maupun HTTP.
        $this->assertFalse(app(ConversationAccess::class)->allows($this->member->id, $conversation));
        $this->actingAs($this->member)->withHeader('X-Household-Id', $this->household->id)->getJson("/chat/{$conversation->id}/messages")->assertForbidden();
        $this->expectException(AuthorizationException::class);
        $this->messages()->poll($conversation, $this->member->id);
    }

    public function test_pengguna_yang_dikeluarkan_tidak_bisa_mengirim_dan_keanggotaan_ditutup(): void
    {
        $conversation = $this->householdConversation();
        $this->removeFromHousehold($this->member);

        $this->assertNotNull(ConversationMember::query()->where('conversation_id', $conversation->id)->where('user_id', $this->member->id)->value('left_at'));
        $this->expectException(AuthorizationException::class);
        $this->messages()->send($conversation, $this->member->id, 'masih bisa?');
    }

    public function test_pengguna_yang_dikeluarkan_tetap_menjadi_anggota_rumah_tangga_lain_tanpa_akses_ke_percakapan_lama(): void
    {
        $other = World::user('Pemilik Lain');
        $hOther = World::household($other, ['name' => 'Rumah Lain']);
        app(MemberService::class)->add($hOther->id, World::personId($this->member), 'member', $other->id);

        $this->removeFromHousehold($this->member);
        $conversation = $this->householdConversation();

        $this->assertFalse(app(ConversationAccess::class)->allows($this->member->id, $conversation));
        $this->assertTrue(app(ConversationAccess::class)->allows($this->member->id, $this->householdConversation($hOther)));
    }

    public function test_isi_pesan_terenkripsi_di_database(): void
    {
        $conversation = $this->householdConversation();
        $message = $this->messages()->send($conversation, $this->owner->id, 'nomor rekening 1234-5678');

        $raw = (string) DB::table('messages')->where('id', $message->id)->value('body');
        $this->assertNotSame('nomor rekening 1234-5678', $raw);
        $this->assertStringNotContainsString('1234-5678', $raw);
        $this->assertSame('nomor rekening 1234-5678', Message::query()->find($message->id)->body);
    }

    public function test_polling_pesan_baru_dengan_parameter_after(): void
    {
        $conversation = $this->householdConversation();
        $first = $this->messages()->send($conversation, $this->owner->id, 'satu');

        $res = $this->actingAs($this->member)->getJson("/chat/{$conversation->id}/messages")->assertOk();
        $this->assertSame(['satu'], array_column($res->json('messages'), 'body'));
        $this->assertFalse($res->json('messages.0.mine'));

        $this->messages()->send($conversation, $this->owner->id, 'dua');
        $this->messages()->send($conversation, $this->owner->id, 'tiga');

        $res = $this->actingAs($this->member)->getJson("/chat/{$conversation->id}/messages?after={$first->id}")->assertOk();
        $this->assertSame(['dua', 'tiga'], array_column($res->json('messages'), 'body'));
        $this->assertSame('Pemilik', $res->json('messages.0.sender_name'));
    }

    public function test_polling_menyertakan_pesan_yang_diubah_dan_dihapus(): void
    {
        $conversation = $this->householdConversation();
        $m1 = $this->messages()->send($conversation, $this->owner->id, 'asli');
        $m2 = $this->messages()->send($conversation, $this->owner->id, 'akan dihapus');

        $first = $this->actingAs($this->member)->getJson("/chat/{$conversation->id}/messages")->assertOk();
        $since = $first->json('server_time');
        $after = $m2->id;

        $this->messages()->edit($conversation, $this->owner->id, $m1->id, 'sudah diubah');
        $this->messages()->delete($conversation, $this->owner->id, $m2->id);

        $res = $this->actingAs($this->member)->getJson("/chat/{$conversation->id}/messages?after={$after}&since={$since}")->assertOk();
        $this->assertSame([], $res->json('messages'));
        $updated = collect($res->json('updated'))->keyBy('id');
        $this->assertSame('sudah diubah', $updated[$m1->id]['body']);
        $this->assertTrue($updated[$m1->id]['edited']);
        $this->assertTrue($updated[$m2->id]['deleted']);
        $this->assertNull($updated[$m2->id]['body']);
    }

    public function test_hanya_pengirim_yang_boleh_mengubah_atau_menghapus_pesan(): void
    {
        $conversation = $this->householdConversation();
        $message = $this->messages()->send($conversation, $this->owner->id, 'milik pemilik');

        $this->actingAs($this->member)->putJson("/chat/{$conversation->id}/messages/{$message->id}", ['body' => 'diretas'])->assertForbidden();
        $this->actingAs($this->member)->deleteJson("/chat/{$conversation->id}/messages/{$message->id}")->assertForbidden();
        $this->assertSame('milik pemilik', Message::query()->find($message->id)->body);

        $this->actingAs($this->owner)->putJson("/chat/{$conversation->id}/messages/{$message->id}", ['body' => 'dikoreksi'])->assertOk();
        $this->assertSame('dikoreksi', Message::query()->find($message->id)->body);
    }

    public function test_hapus_pesan_mengosongkan_isi_dan_mencatat_audit_tanpa_isi(): void
    {
        $conversation = $this->householdConversation();
        $message = $this->messages()->send($conversation, $this->owner->id, 'jangan tersisa');
        $this->messages()->edit($conversation, $this->owner->id, $message->id, 'jangan tersisa edit');
        $this->messages()->delete($conversation, $this->owner->id, $message->id);

        $row = DB::table('messages')->where('id', $message->id)->first();
        $this->assertNotNull($row->deleted_at);
        $this->assertSame('', Message::withTrashed()->find($message->id)->body);

        $logs = DB::table('audit_logs')->whereIn('action', ['chat.message_edited', 'chat.message_deleted'])->get();
        $this->assertCount(2, $logs);
        $this->assertStringNotContainsString('jangan tersisa', json_encode($logs));
    }

    public function test_pesan_kosong_dan_terlalu_panjang_ditolak(): void
    {
        $conversation = $this->householdConversation();
        $this->actingAs($this->owner)->postJson("/chat/{$conversation->id}/messages", ['body' => ''])->assertStatus(422);
        $this->actingAs($this->owner)->postJson("/chat/{$conversation->id}/messages", ['body' => str_repeat('x', 4001)])->assertStatus(422);
        $this->assertSame(0, Message::query()->count());
    }

    public function test_balasan_harus_pada_percakapan_yang_sama(): void
    {
        $a = $this->householdConversation();
        $b = app(ConversationService::class)->createGroup($this->owner->id, $this->household->id, 'Grup B', [$this->member->id]);
        $inA = $this->messages()->send($a, $this->owner->id, 'di A');

        $reply = $this->messages()->send($a, $this->member->id, 'balasan', $inA->id);
        $this->assertSame($inA->id, $reply->reply_to_id);

        $this->expectException(DomainRuleViolation::class);
        $this->messages()->send($b, $this->member->id, 'balasan silang', $inA->id);
    }

    public function test_tandai_dibaca_dan_hitung_belum_dibaca(): void
    {
        $conversation = $this->householdConversation();
        $this->messages()->send($conversation, $this->owner->id, 'satu');
        $this->messages()->send($conversation, $this->owner->id, 'dua');

        $this->assertSame(2, $this->messages()->totalUnread($this->member->id, $this->household->id));
        $this->assertSame(0, $this->messages()->totalUnread($this->owner->id, $this->household->id), 'pesan sendiri tidak dihitung');
        $this->actingAs($this->member)->getJson('/chat/unread')->assertOk()->assertJsonPath('total', 2);

        $this->actingAs($this->member)->postJson("/chat/{$conversation->id}/read")->assertOk();
        $this->assertSame(0, $this->messages()->totalUnread($this->member->id, $this->household->id));

        $this->travel(5)->seconds();
        $this->messages()->send($conversation, $this->owner->id, 'tiga');
        $this->assertSame(1, $this->messages()->totalUnread($this->member->id, $this->household->id));
    }

    public function test_pesan_yang_dihapus_tidak_dihitung_belum_dibaca(): void
    {
        $conversation = $this->householdConversation();
        $m = $this->messages()->send($conversation, $this->owner->id, 'akan dihapus');
        $this->assertSame(1, $this->messages()->totalUnread($this->member->id, $this->household->id));
        $this->messages()->delete($conversation, $this->owner->id, $m->id);
        $this->assertSame(0, $this->messages()->totalUnread($this->member->id, $this->household->id));
    }

    public function test_percakapan_langsung_antar_dua_anggota_dan_dipakai_ulang(): void
    {
        $svc = app(ConversationService::class);
        $direct = $svc->createDirect($this->owner->id, $this->member->id, $this->household->id);

        $this->assertSame('direct', $direct->type);
        $this->assertSame($direct->id, $svc->createDirect($this->member->id, $this->owner->id, $this->household->id)->id);

        $third = World::member($this->household, $this->owner, 'member', 'Pihak Ketiga');
        $this->actingAs($third)->getJson("/chat/{$direct->id}/messages")->assertForbidden();
    }

    public function test_percakapan_langsung_dengan_non_anggota_rumah_tangga_ditolak(): void
    {
        $outsider = World::user('Orang Luar');
        $this->expectException(DomainRuleViolation::class);
        app(ConversationService::class)->createDirect($this->owner->id, $outsider->id, $this->household->id);
    }

    public function test_percakapan_langsung_tertutup_bila_lawan_bicara_dikeluarkan(): void
    {
        $direct = app(ConversationService::class)->createDirect($this->owner->id, $this->member->id, $this->household->id);
        $this->removeFromHousehold($this->member);

        $this->assertFalse(app(ConversationAccess::class)->allows($this->owner->id, $direct), 'pihak lain yang dikeluarkan menutup percakapan langsung');
    }

    public function test_grup_hanya_admin_yang_dapat_menambah_anggota(): void
    {
        $extra = World::member($this->household, $this->owner, 'member', 'Calon Anggota');
        $group = app(ConversationService::class)->createGroup($this->owner->id, $this->household->id, 'Liburan', [$this->member->id]);

        $this->actingAs($this->member)->post("/chat/{$group->id}/members", ['user_id' => $extra->id])->assertForbidden();
        $this->actingAs($this->owner)->post("/chat/{$group->id}/members", ['user_id' => $extra->id])->assertRedirect();

        $this->assertTrue(app(ConversationAccess::class)->allows($extra->id, $group));
        $this->actingAs($extra)->postJson("/chat/{$group->id}/messages", ['body' => 'terima kasih'])->assertCreated();
    }

    public function test_grup_menolak_anggota_di_luar_rumah_tangga_dan_judul_kosong(): void
    {
        $outsider = World::user('Orang Luar');
        $svc = app(ConversationService::class);

        try {
            $svc->createGroup($this->owner->id, $this->household->id, 'Grup', [$outsider->id]);
            $this->fail('seharusnya ditolak');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(DomainRuleViolation::class);
        $svc->createGroup($this->owner->id, $this->household->id, '  ', [$this->member->id]);
    }

    public function test_keluar_dari_grup_menutup_akses(): void
    {
        $group = app(ConversationService::class)->createGroup($this->owner->id, $this->household->id, 'Grup', [$this->member->id]);

        $this->actingAs($this->member)->post("/chat/{$group->id}/leave")->assertRedirect(route('chat.index'));
        $this->assertFalse(app(ConversationAccess::class)->allows($this->member->id, $group));
        $this->actingAs($this->member)->getJson("/chat/{$group->id}/messages")->assertForbidden();
    }

    public function test_percakapan_rumah_tangga_tidak_bisa_ditinggalkan(): void
    {
        $this->expectException(DomainRuleViolation::class);
        app(ConversationService::class)->leave($this->member->id, $this->householdConversation());
    }

    public function test_halaman_obrolan_menampilkan_daftar_dan_percakapan(): void
    {
        $conversation = $this->householdConversation();
        $this->messages()->send($conversation, $this->owner->id, 'selamat pagi');

        $this->actingAs($this->member)->get('/chat')->assertOk()->assertSee('Obrolan Keluarga')->assertSee('1 baru');
        $this->actingAs($this->member)->get("/chat/{$conversation->id}")->assertOk()->assertSee('Tulis pesan');
        $this->assertSame(0, $this->messages()->totalUnread($this->member->id, $this->household->id), 'membuka percakapan menandai dibaca');
    }

    public function test_membuat_percakapan_lewat_web(): void
    {
        $this->actingAs($this->owner)->post('/chat', ['type' => 'direct', 'user_id' => $this->member->id])->assertRedirect();
        $this->actingAs($this->owner)->post('/chat', ['type' => 'group', 'title' => 'Grup Web', 'members' => [$this->member->id]])->assertRedirect();
        $this->assertSame(2, Conversation::query()->whereIn('type', ['direct', 'group'])->count());
    }

    public function test_lampiran_disimpan_lewat_media_library(): void
    {
        $fake = new FakeMediaLibrary;
        $this->app->instance(MediaLibrary::class, $fake);
        $conversation = $this->householdConversation();

        $this->actingAs($this->owner)->post("/chat/{$conversation->id}/messages", [
            'body' => 'foto liburan', 'attachment' => UploadedFile::fake()->image('liburan.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertCount(1, $fake->stored);
        $row = DB::table('message_attachments')->first();
        $this->assertSame(array_key_first($fake->stored), $row->media_asset_id);
        $this->assertStringNotContainsString('liburan.jpg', (string) $row->file_name, 'nama berkas terenkripsi');

        $res = $this->actingAs($this->member)->getJson("/chat/{$conversation->id}/messages")->assertOk();
        $this->assertSame('liburan.jpg', $res->json('messages.0.attachments.0.name'));
    }

    public function test_lampiran_tanpa_media_library_ditolak_dengan_pesan_jelas(): void
    {
        $conversation = $this->householdConversation();
        $this->actingAs($this->owner)->post("/chat/{$conversation->id}/messages", [
            'body' => '', 'attachment' => UploadedFile::fake()->create('a.pdf', 10),
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_id_percakapan_tidak_valid_atau_tidak_ada_404(): void
    {
        $this->actingAs($this->owner)->getJson('/chat/'.Str::uuid().'/messages')->assertNotFound();
        $this->actingAs($this->owner)->getJson('/chat/bukan-uuid/messages')->assertNotFound();
    }
}
