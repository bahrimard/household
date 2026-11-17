<?php

declare(strict_types=1);

namespace Tests\Feature\Communication;

use App\Modules\Communication\Application\ChildPolicyService;
use App\Modules\Communication\Application\ConversationAccess;
use App\Modules\Communication\Application\ConversationService;
use App\Modules\Communication\Application\MessageService;
use App\Modules\Communication\Domain\ChildChatPolicy;
use App\Modules\Communication\Models\Conversation;
use App\Modules\Family\Application\ManagedAccountService;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class ChildPolicyTest extends FeatureTestCase
{
    private User $guardian;

    private User $other;

    private User $child;

    private string $childPersonId;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->guardian = World::user('Wali');
        $this->household = World::household($this->guardian);
        $this->other = World::member($this->household, $this->guardian, 'member', 'Paman');

        $this->childPersonId = app(ManagedAccountService::class)->createChildAccount(
            $this->household->id, $this->guardian->id, 'Anak Wali', 'anak-'.uniqid().'@example.test', 'Rahasia-Aman-123', '2015-05-05',
        );
        $this->child = User::query()->findOrFail(DB::table('person_user_links')->where('person_id', $this->childPersonId)->value('user_id'));
    }

    private function householdConversation(): Conversation
    {
        return Conversation::query()->where('household_id', $this->household->id)->where('type', 'household')->firstOrFail();
    }

    private function access(User $u, Conversation $c): bool
    {
        return app(ConversationAccess::class)->allows($u->id, $c);
    }

    private function setPolicy(ChildChatPolicy $policy): void
    {
        app(ChildPolicyService::class)->set($this->guardian->id, $this->household->id, $this->childPersonId, $policy);
    }

    public function test_default_terbatas_anak_boleh_di_percakapan_rumah_tangga_yang_ada_walinya(): void
    {
        $this->assertSame(ChildChatPolicy::Restricted, app(ChildPolicyService::class)->policyFor($this->household->id, $this->childPersonId));
        $conversation = $this->householdConversation();

        $this->assertTrue($this->access($this->child, $conversation));
        $this->actingAs($this->child)->postJson("/chat/{$conversation->id}/messages", ['body' => 'halo semua'])->assertCreated();
    }

    public function test_terbatas_menolak_percakapan_tanpa_wali(): void
    {
        $this->expectException(DomainRuleViolation::class);
        app(ConversationService::class)->createDirect($this->other->id, $this->child->id, $this->household->id);
    }

    public function test_terbatas_mengizinkan_percakapan_langsung_dengan_wali(): void
    {
        $direct = app(ConversationService::class)->createDirect($this->child->id, $this->guardian->id, $this->household->id);
        $this->assertTrue($this->access($this->child, $direct));
        $this->actingAs($this->child)->postJson("/chat/{$direct->id}/messages", ['body' => 'Ayah, jemput ya'])->assertCreated();
    }

    public function test_grup_tanpa_wali_ditolak_untuk_anak_terbatas_tetapi_dengan_wali_diizinkan(): void
    {
        $svc = app(ConversationService::class);
        $group = $svc->createGroup($this->guardian->id, $this->household->id, 'Keluarga inti', [$this->child->id, $this->other->id]);
        $this->assertTrue($this->access($this->child, $group));

        $this->expectException(DomainRuleViolation::class);
        $svc->createGroup($this->other->id, $this->household->id, 'Tanpa wali', [$this->child->id]);
    }

    public function test_perubahan_kebijakan_berlaku_langsung_pada_percakapan_yang_sudah_ada(): void
    {
        $direct = app(ConversationService::class)->createDirect($this->child->id, $this->guardian->id, $this->household->id);
        $this->setPolicy(ChildChatPolicy::Disabled);

        $this->assertFalse($this->access($this->child, $direct));
        $this->assertFalse($this->access($this->child, $this->householdConversation()));
        $this->actingAs($this->child)->getJson("/chat/{$direct->id}/messages")->assertForbidden();
        $this->actingAs($this->child)->postJson("/chat/{$direct->id}/messages", ['body' => 'masih bisa?'])->assertForbidden();
        $this->assertTrue($this->access($this->guardian, $direct), 'wali tetap dapat mengakses');
    }

    public function test_dinonaktifkan_menolak_pembuatan_percakapan_dengan_anak(): void
    {
        $this->setPolicy(ChildChatPolicy::Disabled);
        $this->expectException(DomainRuleViolation::class);
        app(ConversationService::class)->createDirect($this->guardian->id, $this->child->id, $this->household->id);
    }

    public function test_diizinkan_membuka_percakapan_dengan_non_wali(): void
    {
        $this->setPolicy(ChildChatPolicy::Allowed);
        $direct = app(ConversationService::class)->createDirect($this->other->id, $this->child->id, $this->household->id);

        $this->assertTrue($this->access($this->child, $direct));
        $this->actingAs($this->child)->postJson("/chat/{$direct->id}/messages", ['body' => 'hai Paman'])->assertCreated();
    }

    public function test_beralih_ke_terbatas_memutus_percakapan_non_wali(): void
    {
        $this->setPolicy(ChildChatPolicy::Allowed);
        $direct = app(ConversationService::class)->createDirect($this->other->id, $this->child->id, $this->household->id);
        $this->setPolicy(ChildChatPolicy::Restricted);

        $this->assertFalse($this->access($this->child, $direct));
        $this->assertTrue($this->access($this->other, $direct));
    }

    public function test_anak_dinonaktifkan_tidak_menghitung_belum_dibaca(): void
    {
        $this->setPolicy(ChildChatPolicy::Disabled);
        app(MessageService::class)->send($this->householdConversation(), $this->guardian->id, 'info');

        $this->assertSame(0, app(MessageService::class)->totalUnread($this->child->id, $this->household->id));
    }

    public function test_hanya_wali_atau_pemilik_yang_dapat_mengatur_kebijakan(): void
    {
        $this->actingAs($this->other)->put("/chat/policies/{$this->childPersonId}", ['policy' => 'allowed'])->assertForbidden();
        $this->actingAs($this->child)->put("/chat/policies/{$this->childPersonId}", ['policy' => 'allowed'])->assertForbidden();
        $this->assertSame(0, DB::table('child_chat_policies')->count());

        $this->actingAs($this->guardian)->put("/chat/policies/{$this->childPersonId}", ['policy' => 'disabled'])->assertRedirect();
        $this->assertSame('disabled', DB::table('child_chat_policies')->value('policy'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'chat.child_policy_changed')->count());
    }

    public function test_kebijakan_hanya_untuk_anak_dan_nilai_valid(): void
    {
        $this->actingAs($this->guardian)->put("/chat/policies/{$this->childPersonId}", ['policy' => 'sembarang'])->assertSessionHasErrors('policy');

        $this->expectException(DomainRuleViolation::class);
        app(ChildPolicyService::class)->set($this->guardian->id, $this->household->id, World::personId($this->other), ChildChatPolicy::Allowed);
    }

    public function test_pemilik_non_wali_boleh_mengatur_tetapi_anggota_biasa_tidak(): void
    {
        $owner = World::user('Pemilik Lain');
        $h = World::household($owner);
        $guardian = World::member($h, $owner, 'member', 'Orang Tua');
        $personId = app(ManagedAccountService::class)->createChildAccount($h->id, $guardian->id, 'Anak X', 'x-'.uniqid().'@example.test', 'Rahasia-Aman-123', '2014-01-01');

        $svc = app(ChildPolicyService::class);
        $this->assertTrue($svc->canManage($owner->id, $h->id, $personId));
        $this->assertTrue($svc->canManage($guardian->id, $h->id, $personId));

        $stranger = World::member($h, $owner, 'admin', 'Admin Biasa');
        $this->assertFalse($svc->canManage($stranger->id, $h->id, $personId));
        $this->expectException(AuthorizationException::class);
        $svc->set($stranger->id, $h->id, $personId, ChildChatPolicy::Allowed);
    }

    public function test_halaman_pengaturan_menampilkan_anak_yang_dapat_diatur(): void
    {
        $this->actingAs($this->guardian)->get('/chat/policies')->assertOk()->assertSee('Anak Wali');
        $this->actingAs($this->other)->get('/chat/policies')->assertOk()->assertDontSee('Anak Wali');
    }
}
