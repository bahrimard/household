<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Lintas-cutting (5): header Idempotency-Key pada API keuangan dan aset. Pengiriman ganda (klien offline yang mengulang)
 * tidak menggandakan transaksi, jurnal, aset, maupun saldo; kunci yang sama di rumah tangga lain tidak bertabrakan.
 */
final class IdempotencyApiTest extends FeatureTestCase
{
    use ScenarioHelpers;

    public function test_pengiriman_ganda_tidak_menggandakan_transaksi_jurnal_dan_aset(): void
    {
        $owner = World::user('Pemilik Offline');
        $household = World::household($owner);
        $h = $household->id;
        $headers = fn (?string $key = null, ?string $household = null) => ['X-Household-Id' => $household ?? $h] + ($key !== null ? ['Idempotency-Key' => $key] : []);

        $this->actingAs($owner)->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1'])->assertSessionHasNoErrors();
        $bank = $this->acc($h, '1210');
        $this->post('/finance/opening-balance', ['date' => '2026-03-01', 'balances' => [$bank => '10000000'], 'idempotency_key' => 'saldo-awal-1'])->assertSessionHasNoErrors();
        $this->post('/finance/opening-balance', ['date' => '2026-03-01', 'balances' => [$bank => '10000000'], 'idempotency_key' => 'saldo-awal-1'])->assertSessionHasNoErrors();
        $this->assertSame('10000000.0000', $this->net($bank), 'saldo awal dikirim dua kali tidak menggandakan saldo');
        $this->forgetAuth();
        Sanctum::actingAs($owner, ['*']);

        $payload = ['type' => 'expense', 'occurred_on' => '2026-03-05', 'description' => 'Makan siang offline', 'amount' => '75000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'post' => true];

        // 1. Transaksi diposting: kirim tiga kali dengan kunci yang sama.
        $first = $this->postJson('/api/v1/finance/transactions', $payload, $headers('tx-001'))->assertCreated();
        $replay1 = $this->postJson('/api/v1/finance/transactions', $payload, $headers('tx-001'))->assertOk();
        $replay2 = $this->postJson('/api/v1/finance/transactions', $payload, $headers('tx-001'))->assertOk();
        $this->assertSame($first->json('data.id'), $replay1->json('data.id'));
        $this->assertSame($first->json('data.id'), $replay2->json('data.id'));
        $this->assertTrue($replay1->json('replayed'));
        $replay1->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(1, DB::table('transactions')->where('household_id', $h)->where('description', 'Makan siang offline')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('transaction_id', $first->json('data.id'))->count());
        $this->assertSame('9925000.0000', $this->net($bank));

        // 2. Draf lalu diposting dua kali lewat endpoint post: satu jurnal saja.
        $draft = $this->postJson('/api/v1/finance/transactions', ['post' => false] + $payload, $headers('tx-002'))->assertCreated();
        $this->assertSame('draft', $draft->json('data.status'));
        $this->postJson('/api/v1/finance/transactions/'.$draft->json('data.id').'/post', [], $headers())->assertOk();
        $again = $this->postJson('/api/v1/finance/transactions/'.$draft->json('data.id').'/post', [], $headers());
        $this->assertContains($again->getStatusCode(), [200, 409, 422], 'posting ulang idempoten atau ditolak, tidak menggandakan jurnal');
        $this->assertSame(1, DB::table('journal_entries')->where('transaction_id', $draft->json('data.id'))->count());
        $this->assertSame('9850000.0000', $this->net($bank));
        // Pengiriman ulang kunci tx-002 setelah diposting tetap mengembalikan transaksi yang sama.
        $this->postJson('/api/v1/finance/transactions', ['post' => false] + $payload, $headers('tx-002'))->assertOk()->assertJsonPath('data.id', $draft->json('data.id'));
        $this->assertSame(1, DB::table('journal_entries')->where('transaction_id', $draft->json('data.id'))->count());

        // 3. Void dua kali: satu jurnal pembalik.
        $this->postJson('/api/v1/finance/transactions/'.$draft->json('data.id').'/void', ['reason' => 'salah catat'], $headers())->assertOk();
        $voidAgain = $this->postJson('/api/v1/finance/transactions/'.$draft->json('data.id').'/void', ['reason' => 'salah catat'], $headers());
        $this->assertContains($voidAgain->getStatusCode(), [200, 409, 422]);
        $this->assertSame(1, DB::table('journal_entries')->where('transaction_id', $draft->json('data.id'))->whereNotNull('reversal_of_id')->count());
        $this->assertSame('9925000.0000', $this->net($bank));

        // 4. Kunci yang sama di rumah tangga lain tidak bertabrakan dan tidak mengembalikan transaksi rumah tangga lain.
        $other = World::user('Pemilik Lain');
        $otherHousehold = World::household($other);
        $this->forgetAuth();
        $this->actingAs($other)->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank Lain', 'type' => 'asset', 'parent_id' => $this->acc($otherHousehold->id, '1200'), 'is_cash' => '1', 'is_postable' => '1']);
        $otherBank = $this->acc($otherHousehold->id, '1210');
        $this->forgetAuth();
        Sanctum::actingAs($other, ['*']);
        $theirs = $this->postJson('/api/v1/finance/transactions', ['from_account_id' => $otherBank, 'category_account_id' => $this->acc($otherHousehold->id, '5100'), 'description' => 'Milik rumah lain', 'amount' => '1000', 'post' => true] + $payload, $headers('tx-001', $otherHousehold->id))->assertCreated();
        $this->assertNotSame($first->json('data.id'), $theirs->json('data.id'));
        $this->assertSame('Milik rumah lain', $theirs->json('data.description'));
        // Pengguna tanpa hak mengirim kunci ke rumah tangga yang bukan miliknya: ditolak, tidak membuat apa pun.
        $this->postJson('/api/v1/finance/transactions', $payload, $headers('tx-001'))->assertForbidden();
        $this->assertSame(2, DB::table('transactions')->where('description', '!=', 'Saldo awal')->where('status', '!=', 'voided')->whereIn('household_id', [$h, $otherHousehold->id])->where('idempotency_key', 'tx-001')->count());

        // 5. Aset: pembelian dua kali → satu aset, satu jurnal; daftarkan sebagai aset dua kali → hanya sekali.
        $this->forgetAuth();
        Sanctum::actingAs($owner, ['*']);
        $asset = [
            'name' => 'Laptop', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'), 'acquisition_date' => '2026-03-06',
            'acquisition_cost' => '5000000', 'useful_life_months' => 36, 'payment_account_id' => $bank,
        ];
        $a1 = $this->postJson('/api/v1/assets', $asset, $headers('asset-001'))->assertCreated();
        $a2 = $this->postJson('/api/v1/assets', $asset, $headers('asset-001'))->assertOk();
        $this->assertSame($a1->json('data.id'), $a2->json('data.id'));
        $this->assertSame(1, DB::table('assets')->where('household_id', $h)->count());
        $this->assertSame(1, DB::table('transactions')->where('household_id', $h)->where('source_type', 'asset')->count());
        $this->assertSame(36, DB::table('depreciation_schedules')->where('asset_id', $a1->json('data.id'))->count());
        $this->assertSame('4925000.0000', $this->net($bank));

        $purchase = $this->postJson('/api/v1/finance/transactions', ['type' => 'purchase', 'occurred_on' => '2026-03-07', 'description' => 'Mesin cuci', 'amount' => '2000000', 'from_account_id' => $bank, 'to_account_id' => $this->acc($h, '1510'), 'post' => true], $headers('tx-003'))->assertCreated();
        $reg = ['transaction_id' => $purchase->json('data.id'), 'category_id' => $asset['category_id']];
        $this->postJson('/api/v1/assets/from-transaction', $reg, $headers())->assertCreated();
        $this->postJson('/api/v1/assets/from-transaction', $reg, $headers())->assertStatus(422);
        $this->assertSame(2, DB::table('assets')->where('household_id', $h)->count());
        $this->assertSame(1, DB::table('assets')->where('acquisition_transaction_id', $purchase->json('data.id'))->count());

        // 6. Jual aset dua kali: satu jurnal pelepasan, saldo tidak berubah pada percobaan kedua.
        $sale = ['disposed_on' => '2026-03-08', 'proceeds' => '4000000', 'proceeds_account_id' => $bank];
        $this->postJson('/api/v1/assets/'.$a1->json('data.id').'/dispose', $sale, $headers())->assertCreated();
        $balance = $this->net($bank);
        $this->postJson('/api/v1/assets/'.$a1->json('data.id').'/dispose', $sale, $headers())->assertStatus(422);
        $this->assertSame($balance, $this->net($bank));
        $this->assertSame(1, DB::table('asset_disposals')->where('asset_id', $a1->json('data.id'))->count());

        // 7. Kunci terlalu panjang ditolak dengan jelas.
        $this->postJson('/api/v1/finance/transactions', $payload, $headers(str_repeat('k', 101)))->assertStatus(422);

        // 8. Pembukuan akhir seimbang.
        $this->assertSame(bcadd((string) DB::table('journal_lines')->where('household_id', $h)->sum('debit'), '0', 4), bcadd((string) DB::table('journal_lines')->where('household_id', $h)->sum('credit'), '0', 4));
    }
}
