<?php

declare(strict_types=1);

namespace Tests\Feature\Communication;

use App\Modules\Communication\Application\MessageService;
use App\Modules\Communication\Application\NoteService;
use App\Modules\Communication\Infrastructure\CommunicationDataExporter;
use App\Modules\Communication\Infrastructure\UnreadChatWidget;
use App\Modules\Communication\Models\Conversation;
use App\Modules\Communication\Models\Message;
use App\Modules\Communication\Models\PrivateNote;
use App\Modules\Family\Application\MemberService;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Identity\Models\User;
use App\Modules\Planning\Contracts\Notifier;
use App\Shared\Domain\DomainRuleViolation;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Communication\Fakes\FakeNotifier;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class NotesTest extends FeatureTestCase
{
    private User $owner;

    private User $member;

    private User $admin;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = World::user('Pemilik Rumah');
        $this->household = World::household($this->owner);
        $this->admin = World::member($this->household, $this->owner, 'admin', 'Admin');
        $this->member = World::member($this->household, $this->owner, 'member', 'Anggota Pemilik Catatan');
    }

    private function notes(): NoteService
    {
        return app(NoteService::class);
    }

    private function note(?User $by = null, string $title = 'Judul rahasia', string $body = 'isi diary sangat pribadi', ?string $passcode = null): PrivateNote
    {
        $by ??= $this->member;

        return $this->notes()->create($by->id, $this->household->id, ['title' => $title, 'body' => $body], $passcode);
    }

    public function test_crud_catatan_lewat_web(): void
    {
        $this->actingAs($this->member)->post('/notes', ['title' => 'Diary', 'body' => 'hari ini baik'])->assertRedirect();
        $note = PrivateNote::query()->firstOrFail();

        $this->actingAs($this->member)->get("/notes/{$note->id}")->assertOk()->assertSee('hari ini baik');
        $this->actingAs($this->member)->put("/notes/{$note->id}", ['title' => 'Diary 2', 'body' => 'diubah'])->assertRedirect();
        $this->assertSame('diubah', PrivateNote::query()->find($note->id)->body);
        $this->actingAs($this->member)->get('/notes')->assertOk()->assertSee('Diary 2');

        $this->actingAs($this->member)->delete("/notes/{$note->id}")->assertRedirect(route('notes.index'));
        $this->assertNull(PrivateNote::query()->find($note->id));
        $this->actingAs($this->member)->get("/notes/{$note->id}")->assertNotFound();
    }

    public function test_judul_dan_isi_terenkripsi_di_database(): void
    {
        $note = $this->note();
        $row = DB::table('private_notes')->where('id', $note->id)->first();

        $this->assertStringNotContainsString('Judul rahasia', $row->title);
        $this->assertStringNotContainsString('isi diary', $row->body);
        $this->assertSame('isi diary sangat pribadi', PrivateNote::query()->find($note->id)->body);
    }

    public function test_owner_dan_admin_rumah_tangga_tidak_bisa_membuka_catatan_anggota(): void
    {
        $note = $this->note();

        foreach ([$this->owner, $this->admin] as $intruder) {
            app('auth')->forgetGuards();
            $this->actingAs($intruder)->get("/notes/{$note->id}")->assertNotFound();
            $this->actingAs($intruder)->get("/notes/{$note->id}/edit")->assertNotFound();
            $this->actingAs($intruder)->put("/notes/{$note->id}", ['title' => 'x', 'body' => 'dirusak'])->assertNotFound();
            $this->actingAs($intruder)->delete("/notes/{$note->id}")->assertNotFound();
            $this->actingAs($intruder)->post("/notes/{$note->id}/shares", ['user_id' => $intruder->id])->assertNotFound();
            $this->assertFalse($this->notes()->canRead($intruder->id, $note));
        }

        $this->assertSame('isi diary sangat pribadi', PrivateNote::query()->find($note->id)->body);
        $this->assertGreaterThanOrEqual(2, DB::table('audit_logs')->where('action', 'note.access_denied')->where('subject_id', $note->id)->count());
    }

    public function test_daftar_catatan_tidak_memuat_catatan_orang_lain(): void
    {
        $this->note($this->member, 'Catatan Anggota');
        $this->note($this->owner, 'Catatan Pemilik');

        $this->actingAs($this->owner)->get('/notes')->assertOk()->assertSee('Catatan Pemilik')->assertDontSee('Catatan Anggota');
        $this->actingAs($this->admin)->get('/notes')->assertOk()->assertDontSee('Catatan Anggota')->assertDontSee('Catatan Pemilik');
    }

    public function test_orang_luar_dan_lintas_rumah_tangga_ditolak(): void
    {
        $note = $this->note();
        $stranger = World::user('Orang Asing');
        World::household($stranger, ['name' => 'Rumah Asing']);

        $this->actingAs($stranger)->get("/notes/{$note->id}")->assertNotFound();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'note.access_denied')->count());
    }

    public function test_akses_lihat_dicatat_di_audit_tanpa_isi(): void
    {
        $note = $this->note();
        $this->actingAs($this->member)->get("/notes/{$note->id}")->assertOk();

        $log = DB::table('audit_logs')->where('action', 'note.viewed')->first();
        $this->assertNotNull($log);
        $this->assertSame($note->id, $log->subject_id);
        $this->assertSame($this->member->id, $log->user_id);
        $this->assertStringNotContainsString('diary', (string) $log->metadata);
        $this->assertStringNotContainsString('Judul', (string) $log->metadata);
    }

    public function test_berbagi_sementara_penerima_bisa_baca_lalu_kedaluwarsa(): void
    {
        $note = $this->note();
        $notifier = new FakeNotifier;
        $this->app->instance(Notifier::class, $notifier);

        $this->notes()->share($note, $this->member->id, $this->admin->id, new DateTimeImmutable('+2 days'));
        $this->assertCount(1, $notifier->ofType('notes.shared'));

        $this->actingAs($this->admin)->get("/notes/{$note->id}")->assertOk()->assertSee('isi diary sangat pribadi')->assertSee('hanya baca');
        $this->actingAs($this->admin)->get('/notes')->assertOk()->assertSee('Judul rahasia');
        $this->assertSame('share', json_decode((string) DB::table('audit_logs')->where('action', 'note.viewed')->latest('created_at')->value('metadata'), true)['via']);

        // penerima tidak boleh mengubah, menghapus, atau membagikan ulang
        $this->actingAs($this->admin)->put("/notes/{$note->id}", ['title' => 'x', 'body' => 'x'])->assertNotFound();
        $this->actingAs($this->admin)->delete("/notes/{$note->id}")->assertNotFound();
        $this->actingAs($this->admin)->post("/notes/{$note->id}/shares", ['user_id' => $this->owner->id])->assertNotFound();

        $this->travel(3)->days();
        app('auth')->forgetGuards();
        $this->actingAs($this->admin)->get("/notes/{$note->id}")->assertNotFound();
    }

    public function test_berbagi_dapat_dicabut(): void
    {
        $note = $this->note();
        $this->notes()->share($note, $this->member->id, $this->admin->id, new DateTimeImmutable('+2 days'));
        $this->actingAs($this->admin)->get("/notes/{$note->id}")->assertOk();

        $policyId = (string) DB::table('data_sharing_policies')->where('resource_id', $note->id)->value('id');
        $this->actingAs($this->member)->delete("/notes/{$note->id}/shares/{$policyId}")->assertRedirect();

        app('auth')->forgetGuards();
        $this->actingAs($this->admin)->get("/notes/{$note->id}")->assertNotFound();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'sharing.revoked')->count());
    }

    public function test_pencabutan_hanya_berlaku_untuk_berbagi_milik_catatan_itu(): void
    {
        $a = $this->note($this->member, 'A');
        $b = $this->note($this->owner, 'B');
        $this->notes()->share($b, $this->owner->id, $this->admin->id, new DateTimeImmutable('+2 days'));
        $policyOfB = (string) DB::table('data_sharing_policies')->where('resource_id', $b->id)->value('id');

        $this->actingAs($this->member)->delete("/notes/{$a->id}/shares/{$policyOfB}")->assertStatus(302)->assertSessionHasErrors();
        $this->assertNull(DB::table('data_sharing_policies')->where('id', $policyOfB)->value('revoked_at'));
    }

    public function test_aturan_berbagi_masa_berlaku_dan_penerima(): void
    {
        $note = $this->note();
        $outsider = World::user('Tak Sehunian');

        foreach ([
            fn () => $this->notes()->share($note, $this->member->id, $this->admin->id, new DateTimeImmutable('+1 minute')),
            fn () => $this->notes()->share($note, $this->member->id, $this->admin->id, new DateTimeImmutable('+200 days')),
            fn () => $this->notes()->share($note, $this->member->id, $outsider->id, new DateTimeImmutable('+2 days')),
            fn () => $this->notes()->share($note, $this->member->id, $this->member->id, new DateTimeImmutable('+2 days')),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, DB::table('data_sharing_policies')->count());
    }

    public function test_passcode_menyembunyikan_catatan_sampai_dibuka(): void
    {
        $note = $this->note(passcode: 'kode-rahasia');
        $this->assertNotSame('kode-rahasia', DB::table('private_notes')->where('id', $note->id)->value('passcode_hash'));
        $this->assertTrue(password_verify('kode-rahasia', (string) DB::table('private_notes')->where('id', $note->id)->value('passcode_hash')));

        $this->actingAs($this->member)->get('/notes')->assertOk()->assertSee('Catatan terkunci')->assertDontSee('Judul rahasia');

        $this->actingAs($this->member)->get("/notes/{$note->id}")->assertOk()->assertSee('Buka catatan')->assertDontSee('isi diary');
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'note.viewed')->count(), 'catatan terkunci tidak dihitung dilihat');

        $this->actingAs($this->member)->post("/notes/{$note->id}/unlock", ['passcode' => 'salah-salah'])->assertSessionHasErrors('passcode');
        $this->actingAs($this->member)->get("/notes/{$note->id}")->assertDontSee('isi diary');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'note.unlock_failed')->count());

        $this->actingAs($this->member)->post("/notes/{$note->id}/unlock", ['passcode' => 'kode-rahasia'])->assertRedirect(route('notes.show', $note->id));
        $this->actingAs($this->member)->get("/notes/{$note->id}")->assertOk()->assertSee('isi diary sangat pribadi');

        $this->actingAs($this->member)->post("/notes/{$note->id}/lock")->assertRedirect();
        $this->actingAs($this->member)->get("/notes/{$note->id}")->assertDontSee('isi diary');
    }

    public function test_ubah_dan_hapus_catatan_berpasscode_butuh_buka_kunci(): void
    {
        $note = $this->note(passcode: 'kode-rahasia');
        $this->actingAs($this->member)->get("/notes/{$note->id}/edit")->assertForbidden();
        $this->actingAs($this->member)->put("/notes/{$note->id}", ['title' => 'x', 'body' => 'x'])->assertForbidden();
        $this->actingAs($this->member)->delete("/notes/{$note->id}")->assertForbidden();
        $this->assertNotNull(PrivateNote::query()->find($note->id));
    }

    public function test_percobaan_passcode_dibatasi(): void
    {
        $note = $this->note(passcode: 'kode-rahasia');
        RateLimiter::clear('note-unlock:'.$this->member->id.':'.$note->id);

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->notes()->unlock($note, $this->member->id, 'salah'.$i));
        }
        $this->expectException(DomainRuleViolation::class);
        $this->notes()->unlock($note, $this->member->id, 'kode-rahasia');
    }

    public function test_passcode_terlalu_pendek_ditolak(): void
    {
        $this->expectException(DomainRuleViolation::class);
        $this->note(passcode: '123');
    }

    public function test_penerima_berbagi_tidak_terkena_passcode_pemilik(): void
    {
        $note = $this->note(passcode: 'kode-rahasia');
        // berbagi butuh pemilik membuka kunci terlebih dulu di web; di layanan cukup pemilik.
        $this->notes()->share($note, $this->member->id, $this->admin->id, new DateTimeImmutable('+1 day'));
        $this->actingAs($this->admin)->get("/notes/{$note->id}")->assertOk()->assertSee('isi diary sangat pribadi');
    }

    public function test_hapus_catatan_mencabut_berbagi_dan_mengosongkan_isi(): void
    {
        $note = $this->note();
        $this->notes()->share($note, $this->member->id, $this->admin->id, new DateTimeImmutable('+1 day'));
        $this->notes()->delete($note, $this->member->id);

        $this->assertNotNull(DB::table('data_sharing_policies')->where('resource_id', $note->id)->value('revoked_at'));
        $this->assertNotNull(DB::table('private_notes')->where('id', $note->id)->value('deleted_at'));
        $this->assertSame('', PrivateNote::withTrashed()->find($note->id)->body);
    }

    public function test_sematkan_catatan_mengurutkan_lebih_dulu(): void
    {
        $a = $this->note($this->member, 'Pertama');
        $b = $this->note($this->member, 'Kedua');
        $this->actingAs($this->member)->post("/notes/{$a->id}/pin")->assertRedirect();

        $ids = $this->notes()->ownedBy($this->member->id)->pluck('id')->all();
        $this->assertSame([$a->id, $b->id], $ids);
    }

    public function test_pemilik_tetap_memiliki_catatan_setelah_keluar_dari_rumah_tangga(): void
    {
        $note = $this->note();
        $memberRowId = DB::table('household_members')->where('person_id', World::personId($this->member))->value('id');
        app(MemberService::class)->remove($this->household->id, (string) $memberRowId, $this->owner->id, 'owner');

        $this->assertTrue($this->notes()->isOwner($this->member->id, $note));
    }

    public function test_ekspor_data_pribadi_dan_anonimisasi(): void
    {
        $note = $this->note();
        $conversation = Conversation::query()->where('household_id', $this->household->id)->where('type', 'household')->firstOrFail();
        app(MessageService::class)->send($conversation, $this->member->id, 'pesan saya');

        $export = app(CommunicationDataExporter::class)->export($this->member->id);
        $this->assertSame('pesan saya', $export['messages'][0]['body']);
        $this->assertSame('isi diary sangat pribadi', $export['notes'][0]['body']);
        $this->assertSame([], app(CommunicationDataExporter::class)->export($this->admin->id)['notes']);

        event(new UserAnonymized($this->member->id));

        $this->assertNull(PrivateNote::withTrashed()->find($note->id));
        $this->assertSame('', Message::withTrashed()->where('sender_user_id', $this->member->id)->firstOrFail()->body);
        $this->assertSame(0, DB::table('conversation_members')->where('user_id', $this->member->id)->whereNull('left_at')->count());
    }

    public function test_widget_dasbor_menampilkan_jumlah_belum_dibaca_tanpa_isi(): void
    {
        $conversation = Conversation::query()->where('household_id', $this->household->id)->where('type', 'household')->firstOrFail();
        $widget = app(UnreadChatWidget::class);
        $this->assertNull($widget->render($this->household->id, $this->admin->id));

        app(MessageService::class)->send($conversation, $this->member->id, 'isi pesan rahasia');
        $html = (string) $widget->render($this->household->id, $this->admin->id);
        $this->assertStringContainsString('1', $html);
        $this->assertStringNotContainsString('isi pesan rahasia', $html);
    }
}
