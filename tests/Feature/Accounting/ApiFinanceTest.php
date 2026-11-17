<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Models\Transaction;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class ApiFinanceTest extends FeatureTestCase
{
    use FinanceFixtures;

    /** @return array<string, string> */
    private function headers(string $householdId, ?string $key = null): array
    {
        return ['X-Household-Id' => $householdId] + ($key !== null ? ['Idempotency-Key' => $key] : []);
    }

    public function test_api_menolak_tanpa_token_dan_tanpa_rumah_tangga(): void
    {
        [$user, $h] = $this->ownerWithHousehold();

        $this->getJson('/api/v1/finance/accounts', $this->headers($h->id))->assertUnauthorized();

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/finance/accounts', ['X-Household-Id' => '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa'])->assertForbidden();
    }

    public function test_daftar_akun_dan_detail_akun(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->income($h->id, $user, $bank, '1000', '2026-03-01');
        Sanctum::actingAs($user);

        $list = $this->getJson('/api/v1/finance/accounts?with_balance=1&as_of=2026-03-31', $this->headers($h->id))->assertOk();
        $row = collect($list->json('data'))->firstWhere('code', '1210');
        $this->assertSame('1000.0000', $row['balance']);
        $this->assertTrue($row['is_cash']);
        $this->getJson("/api/v1/finance/accounts/{$bank}", $this->headers($h->id))->assertOk()->assertJsonPath('data.code', '1210');
        $this->getJson('/api/v1/finance/accounts/bukan-uuid', $this->headers($h->id))->assertNotFound();
    }

    public function test_crud_draf_post_dan_void_lewat_api(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        Sanctum::actingAs($user);
        $body = ['type' => 'income', 'occurred_on' => '2026-03-05', 'description' => 'Gaji', 'amount' => '8000000', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')];

        $created = $this->postJson('/api/v1/finance/transactions', $body, $this->headers($h->id))->assertCreated()->assertJsonPath('data.status', 'draft');
        $id = $created->json('data.id');

        $this->putJson("/api/v1/finance/transactions/{$id}", ['description' => 'Gaji Maret', 'amount' => '8500000'] + $body, $this->headers($h->id))->assertOk()->assertJsonPath('data.amount', '8500000.0000');
        $this->getJson("/api/v1/finance/transactions/{$id}", $this->headers($h->id))->assertOk()->assertJsonPath('data.description', 'Gaji Maret');

        $this->postJson("/api/v1/finance/transactions/{$id}/post", [], $this->headers($h->id))->assertOk()->assertJsonPath('data.status', 'posted')->assertJsonCount(2, 'data.journal');
        $this->putJson("/api/v1/finance/transactions/{$id}", $body, $this->headers($h->id))->assertStatus(422);
        $this->deleteJson("/api/v1/finance/transactions/{$id}", [], $this->headers($h->id))->assertStatus(422);

        $this->postJson("/api/v1/finance/transactions/{$id}/void", [], $this->headers($h->id))->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/finance/transactions/{$id}/void", ['reason' => 'Salah'], $this->headers($h->id))->assertOk()->assertJsonPath('data.status', 'voided');
        $this->assertSame('0.0000', $this->net($bank));

        $draft = $this->postJson('/api/v1/finance/transactions', $body, $this->headers($h->id))->json('data.id');
        $this->deleteJson("/api/v1/finance/transactions/{$draft}", [], $this->headers($h->id))->assertNoContent();
    }

    public function test_api_idempotency_key_dan_post_langsung(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        Sanctum::actingAs($user);
        $body = ['type' => 'expense', 'occurred_on' => '2026-03-05', 'description' => 'Makan siang', 'amount' => 45000.5, 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100'), 'post' => true];

        $a = $this->postJson('/api/v1/finance/transactions', $body, $this->headers($h->id, 'k-1'))->assertCreated();
        $b = $this->postJson('/api/v1/finance/transactions', $body, $this->headers($h->id, 'k-1'))->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame($a->json('data.id'), $b->json('data.id'));
        $this->assertSame('posted', $a->json('data.status'));
        $this->assertSame(1, Transaction::query()->where('household_id', $h->id)->count());
        $this->assertSame('-45000.5000', $this->net($bank));
    }

    public function test_api_validasi_input_mengembalikan_422(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/finance/transactions', ['type' => 'expense'], $this->headers($h->id))->assertStatus(422)->assertJsonValidationErrors(['occurred_on', 'description']);
        $this->postJson('/api/v1/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-01', 'description' => 'x', 'amount' => ['1']], $this->headers($h->id))->assertStatus(422);
        $this->postJson('/api/v1/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-01', 'description' => 'x', 'amount' => '-5', 'from_account_id' => $this->acc($h->id, '1100'), 'category_account_id' => $this->acc($h->id, '5100')], $this->headers($h->id))->assertStatus(422);
    }

    public function test_api_daftar_dengan_filter_dan_paginasi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        foreach (range(1, 5) as $i) {
            $this->expense($h->id, $user, $bank, (string) ($i * 1000), sprintf('2026-03-%02d', $i));
        }
        Sanctum::actingAs($user);

        $page = $this->getJson('/api/v1/finance/transactions?per_page=2&type=expense', $this->headers($h->id))->assertOk();
        $this->assertCount(2, $page->json('data'));
        $this->assertSame(5, $page->json('meta.total'));
        $this->assertSame('2026-03-05', $page->json('data.0.occurred_on'));
        $this->getJson('/api/v1/finance/transactions?from=2026-03-04', $this->headers($h->id))->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/finance/transactions?status=zzz', $this->headers($h->id))->assertStatus(422);
    }

    public function test_api_laporan(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->income($h->id, $user, $bank, '1000', '2026-03-01');
        $this->expense($h->id, $user, $bank, '250', '2026-03-02');
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/finance/reports/balance-sheet?as_of=2026-03-31', $this->headers($h->id))->assertOk()->assertJsonPath('data.net_worth', '750.0000')->assertJsonPath('data.balanced', true);
        $this->getJson('/api/v1/finance/reports/income-statement?view=monthly&date=2026-03-15', $this->headers($h->id))->assertOk()->assertJsonPath('data.net', '750.0000');
        $this->getJson('/api/v1/finance/reports/cash-flow?view=monthly&date=2026-03-15', $this->headers($h->id))->assertOk()->assertJsonPath('data.net', '750.0000');
        $this->getJson('/api/v1/finance/reports/trial-balance?as_of=2026-03-31', $this->headers($h->id))->assertOk()->assertJsonPath('data.balanced', true);
        $this->getJson('/api/v1/finance/reports/dashboard?view=monthly&date=2026-03-15', $this->headers($h->id))->assertOk()->assertJsonPath('data.savings_rate', '75.00');
        $this->getJson('/api/v1/finance/reports/income-statement?view=custom&from=2026-04-01&to=2026-03-01', $this->headers($h->id))->assertStatus(422);
    }

    public function test_api_anak_eksternal_dan_pengguna_rumah_tangga_lain_ditolak(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        [$outsider] = $this->ownerWithHousehold('Rumah Lain');
        $bank = $this->bank($h->id, $owner);
        $posted = $this->income($h->id, $owner, $bank, '100');
        $body = ['type' => 'income', 'occurred_on' => '2026-03-05', 'description' => 'x', 'amount' => '1', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')];

        foreach (['child', 'external'] as $role) {
            Sanctum::actingAs(World::member($h, $owner, $role));
            $this->getJson('/api/v1/finance/accounts', $this->headers($h->id))->assertForbidden();
            $this->getJson('/api/v1/finance/transactions', $this->headers($h->id))->assertForbidden();
            $this->getJson("/api/v1/finance/transactions/{$posted->transactionId}", $this->headers($h->id))->assertForbidden();
            $this->postJson('/api/v1/finance/transactions', $body, $this->headers($h->id))->assertForbidden();
            $this->postJson("/api/v1/finance/transactions/{$posted->transactionId}/void", ['reason' => 'x'], $this->headers($h->id))->assertForbidden();
            $this->getJson('/api/v1/finance/reports/balance-sheet', $this->headers($h->id))->assertForbidden();
        }

        // Pengguna rumah tangga lain: header ke rumah tangga korban → 403; tanpa header → konteks rumah tangganya sendiri (404 pada ID korban).
        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/finance/transactions', $this->headers($h->id))->assertForbidden();
        $this->postJson('/api/v1/finance/transactions', $body, $this->headers($h->id))->assertForbidden();
        $this->getJson("/api/v1/finance/transactions/{$posted->transactionId}")->assertNotFound();
        $this->getJson("/api/v1/finance/accounts/{$bank}")->assertNotFound();
        $this->postJson("/api/v1/finance/transactions/{$posted->transactionId}/void", ['reason' => 'x'])->assertNotFound();
        $this->deleteJson("/api/v1/finance/transactions/{$posted->transactionId}")->assertNotFound();
        $this->assertSame('posted', Transaction::query()->findOrFail($posted->transactionId)->status);
    }

    public function test_api_member_tidak_dapat_menyetujui_admin_dapat(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $owner);
        $member = World::member($h, $owner, 'member');
        $admin = World::member($h, $owner, 'admin');
        $tx = $this->draftTx($h->id, $member, ['type' => 'expense', 'amount' => '10', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100')]);

        Sanctum::actingAs($member);
        $this->postJson("/api/v1/finance/transactions/{$tx->id}/submit", [], $this->headers($h->id))->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson("/api/v1/finance/transactions/{$tx->id}/approve", [], $this->headers($h->id))->assertForbidden();
        $this->postJson("/api/v1/finance/transactions/{$tx->id}/post", [], $this->headers($h->id))->assertStatus(422);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/finance/transactions/{$tx->id}/approve", [], $this->headers($h->id))->assertOk();
        Sanctum::actingAs($member);
        $this->postJson("/api/v1/finance/transactions/{$tx->id}/post", [], $this->headers($h->id))->assertOk()->assertJsonPath('data.status', 'posted');
    }
}
