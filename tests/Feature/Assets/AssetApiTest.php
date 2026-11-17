<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Assets\Application\DepreciationRunner;
use App\Modules\Assets\Models\Asset;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;

final class AssetApiTest extends FeatureTestCase
{
    use AssetFixtures;

    public function test_api_menolak_tanpa_token_dan_tanpa_rumah_tangga_yang_sah(): void
    {
        [$user, $h] = $this->ownerWithHousehold();

        $this->getJson('/api/v1/assets', $this->apiHeaders($h->id))->assertUnauthorized();
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/assets', ['X-Household-Id' => '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa'])->assertForbidden();
        $this->getJson('/api/v1/assets/bukan-uuid', $this->apiHeaders($h->id))->assertNotFound();
    }

    public function test_buat_daftar_dan_detail_aset(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        Sanctum::actingAs($user);

        $created = $this->postJson('/api/v1/assets', $this->laptopData($bank), $this->apiHeaders($h->id))->assertCreated()
            ->assertJsonPath('data.name', 'Laptop Kerja')->assertJsonPath('data.acquisition_cost', '15000000.0000')->assertJsonPath('data.status', 'active')
            ->assertJsonPath('replayed', false);
        $id = $created->json('data.id');
        $this->assertNotNull($created->json('data.acquisition_transaction_id'));

        $list = $this->getJson('/api/v1/assets?q=laptop', $this->apiHeaders($h->id))->assertOk();
        $this->assertSame($id, $list->json('data.0.id'));
        $this->assertSame('15000000.0000', $list->json('data.0.acquisition_cost'));
        $this->assertSame(1, $list->json('meta.total'));
        $this->getJson("/api/v1/assets/{$id}", $this->apiHeaders($h->id))->assertOk()->assertJsonPath('data.serial_number', 'SN-001')->assertJsonStructure(['data' => ['owners', 'valuations', 'disposal', 'book_value', 'accumulated_depreciation']]);
        $this->getJson("/api/v1/assets/{$id}/schedule", $this->apiHeaders($h->id))->assertOk()->assertJsonCount(60, 'data')->assertJsonPath('data.0.status', 'scheduled');
    }

    public function test_idempotency_key_mengembalikan_aset_yang_sama(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        Sanctum::actingAs($user);

        $a = $this->postJson('/api/v1/assets', $this->laptopData($bank), $this->apiHeaders($h->id, 'abc-1'))->assertCreated();
        $b = $this->postJson('/api/v1/assets', $this->laptopData($bank), $this->apiHeaders($h->id, 'abc-1'))->assertOk()->assertJsonPath('replayed', true)->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame($a->json('data.id'), $b->json('data.id'));
        $this->assertSame(1, Asset::query()->count());
        $this->assertSame('85000000.0000', $this->net($bank));
    }

    public function test_jumlah_json_numerik_diterima_tanpa_float_di_buku_besar(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/assets', $this->laptopData($bank, ['acquisition_cost' => 1234567.5, 'salvage_value' => 100000]), $this->apiHeaders($h->id))->assertCreated()
            ->assertJsonPath('data.acquisition_cost', '1234567.5000');
        $this->assertSame('1234567.5000', $this->net($this->acc($h->id, '1510')));
    }

    public function test_validasi_api_mengembalikan_422(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/assets', [], $this->apiHeaders($h->id))->assertStatus(422)->assertJsonValidationErrors(['name', 'category_id', 'acquisition_cost']);
        $this->postJson('/api/v1/assets', $this->laptopData($bank, ['salvage_value' => '99999999']), $this->apiHeaders($h->id))->assertStatus(422)->assertJsonValidationErrors('salvage_value');
        $this->postJson('/api/v1/assets', $this->laptopData($bank, ['owners' => [['person_id' => '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa', 'percent' => '100']]]), $this->apiHeaders($h->id))->assertStatus(422);
        $this->assertSame(0, Asset::query()->count());
    }

    public function test_daftarkan_dari_transaksi_lewat_api(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $purchase = $this->postedPurchase($h->id, $user, $bank);
        $expense = $this->postedExpense($h->id, $user, $bank);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/assets/from-transaction', ['transaction_id' => $expense->transactionId, 'category_id' => $this->categoryId()], $this->apiHeaders($h->id))->assertStatus(422);
        $ok = $this->postJson('/api/v1/assets/from-transaction', ['transaction_id' => $purchase->transactionId, 'category_id' => $this->categoryId()], $this->apiHeaders($h->id))->assertCreated();
        $this->assertSame('4500000.0000', $ok->json('data.acquisition_cost'));
        $this->postJson('/api/v1/assets/from-transaction', ['transaction_id' => $purchase->transactionId, 'category_id' => $this->categoryId()], $this->apiHeaders($h->id))->assertStatus(422);
    }

    public function test_dispose_dan_valuasi_lewat_api(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        app(DepreciationRunner::class)->run($h->id, '2025-12-31');
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/assets/{$asset->id}/valuations", ['valued_on' => '2025-12-01', 'type' => 'market', 'amount' => '8500000'], $this->apiHeaders($h->id))
            ->assertCreated()->assertJsonPath('data.amount', '8500000.0000');
        $this->postJson("/api/v1/assets/{$asset->id}/valuations", ['valued_on' => '2025-12-01', 'type' => 'x', 'amount' => '1'], $this->apiHeaders($h->id))->assertStatus(422);

        $advice = $this->getJson("/api/v1/assets/{$asset->id}/price-advice?as_of=2025-12-31&policy=book_value&selling_fee_percent=5&price=12000000", $this->apiHeaders($h->id))->assertOk();
        $this->assertSame('9600000.0000', $advice->json('data.book_value'));
        $this->assertNotSame($advice->json('data.book_value'), $advice->json('data.estimated_market_value'));
        $this->assertSame('valuation', $advice->json('data.market_basis'));

        $this->postJson("/api/v1/assets/{$asset->id}/dispose", ['disposed_on' => '2026-01-20', 'proceeds' => '11000000', 'proceeds_account_id' => $bank, 'counterparty' => 'Pak Andi'], $this->apiHeaders($h->id))
            ->assertCreated()->assertJsonPath('data.gain_loss', '1400000.0000')->assertJsonPath('data.status', 'sold')->assertJsonPath('data.book_value_at_disposal', '9600000.0000');
        $this->postJson("/api/v1/assets/{$asset->id}/dispose", ['disposed_on' => '2026-01-21', 'proceeds' => '1', 'proceeds_account_id' => $bank], $this->apiHeaders($h->id))->assertStatus(422);
        $this->postJson("/api/v1/assets/{$asset->id}/valuations", ['valued_on' => '2026-02-01', 'type' => 'market', 'amount' => '1'], $this->apiHeaders($h->id))->assertStatus(422);
        $this->getJson("/api/v1/assets/{$asset->id}/price-advice", $this->apiHeaders($h->id))->assertStatus(422);
        $this->getJson("/api/v1/assets/{$asset->id}", $this->apiHeaders($h->id))->assertOk()->assertJsonPath('data.status', 'sold')->assertJsonPath('data.disposal.gain_loss', '1400000.0000');
        $this->assertSame(1, DB::table('asset_disposals')->count());
    }
}
