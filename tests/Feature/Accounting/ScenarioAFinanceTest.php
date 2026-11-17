<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Accounting\Models\Transaction;
use App\Modules\Family\Application\InvitationService;
use App\Modules\Family\Contracts\MembershipLookup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** PRD §19.4 Skenario A, bagian keuangan: rumah tangga → pasangan → rekening bank → gaji → belanja → beli peralatan → neraca. */
final class ScenarioAFinanceTest extends FeatureTestCase
{
    use FinanceFixtures;

    public function test_skenario_a_manajemen_keuangan_keluarga_sampai_neraca_benar(): void
    {
        Mail::fake();

        // 1. Pengguna membuat rumah tangga (COA bawaan otomatis tersedia).
        $suami = World::user('Budi Suami', 'budi@example.test');
        $this->actingAs($suami)->post('/households', ['name' => 'Keluarga Budi', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta'])->assertRedirect();
        $householdId = (string) DB::table('households')->where('name', 'Keluarga Budi')->value('id');
        $this->assertSame(42, DB::table('accounts')->where('household_id', $householdId)->count());

        // 2. Mengundang pasangan; pasangan mendaftar lalu menerima undangan.
        $istri = World::user('Siti Istri', 'siti@example.test');
        [, $token] = app(InvitationService::class)->invite($householdId, $suami->id, 'owner', 'siti@example.test', 'member');
        app(InvitationService::class)->accept($token, $istri->id, 'siti@example.test', false);
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($istri->id, $householdId));

        // 3. Membuat rekening bank (lewat UI pengelolaan akun).
        app('auth')->forgetGuards();
        $this->actingAs($suami)->post('/finance/accounts', [
            'code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($householdId, '1200'), 'is_cash' => '1', 'is_postable' => '1',
        ])->assertRedirect(route('finance.accounts.index'));
        $bank = $this->acc($householdId, '1210');

        // 4. Gaji (pemasukan) oleh suami; belanja oleh istri (anggota biasa) dialokasikan ke dirinya.
        $this->post('/finance/transactions', [
            'type' => 'income', 'occurred_on' => '2026-03-01', 'description' => 'Gaji Maret', 'amount' => '12000000',
            'to_account_id' => $bank, 'category_account_id' => $this->acc($householdId, '4100'), 'post' => '1',
        ])->assertRedirect();

        app('auth')->forgetGuards();
        $this->actingAs($istri)->post('/finance/transactions', [
            'type' => 'expense', 'occurred_on' => '2026-03-03', 'description' => 'Belanja bulanan', 'amount' => '1750000',
            'from_account_id' => $bank, 'category_account_id' => $this->acc($householdId, '5100'),
            'person_id' => World::personId($istri), 'post' => '1',
        ])->assertRedirect();

        // 5. Membeli peralatan: tipe purchase ke akun 1510 Elektronik (bukan beban).
        $this->post('/finance/transactions', [
            'type' => 'purchase', 'occurred_on' => '2026-03-10', 'description' => 'Mesin cuci', 'amount' => '4500000',
            'from_account_id' => $bank, 'to_account_id' => $this->acc($householdId, '1510'), 'post' => '1',
        ])->assertRedirect();

        // 6. Neraca benar dan konsisten dengan jurnal.
        $bs = app(ReportService::class)->balanceSheet($householdId, '2026-03-31');
        $this->assertSame('4500000.0000', collect($bs['assets'])->firstWhere('code', '1510')['own']);
        $this->assertSame('5750000.0000', collect($bs['assets'])->firstWhere('code', '1210')['own']); // 12jt − 1,75jt − 4,5jt
        $this->assertSame('10250000.0000', $bs['total_assets']);
        $this->assertSame('0.0000', $bs['total_liabilities']);
        $this->assertSame('10250000.0000', $bs['net_worth']);
        $this->assertSame('10250000.0000', $bs['current_earnings']);
        $this->assertTrue($bs['balanced']);

        // Peralatan bukan beban: beban hanya belanja, dan laba = 12jt − 1,75jt.
        $is = app(ReportService::class)->incomeStatement($householdId, '2026-03-01', '2026-03-31');
        $this->assertSame('1750000.0000', $is['total_expenses']);
        $this->assertSame('10250000.0000', $is['net']);

        // Halaman neraca menampilkan angka yang sama, dan semua transaksi tercatat posted dengan pembuat berbeda.
        app('auth')->forgetGuards();
        $this->actingAs($istri)->get('/finance/reports/balance-sheet?as_of=2026-03-31')->assertOk()->assertSee('Rp 10.250.000')->assertSee('Elektronik');
        $this->assertSame(3, Transaction::query()->where('household_id', $householdId)->where('status', 'posted')->count());
        $this->assertSame(2, Transaction::query()->where('household_id', $householdId)->distinct('created_by')->count('created_by'));
        $this->assertSame(['income', 'expense', 'purchase'], Transaction::query()->where('household_id', $householdId)->orderBy('occurred_on')->pluck('type')->all());

        // Alokasi anggota tercatat di jurnal dan laporan.
        $allocation = collect(app(ReportService::class)->memberAllocation($householdId, '2026-03-01', '2026-03-31'))->firstWhere('person_id', World::personId($istri));
        $this->assertSame('1750000.0000', $allocation['expenses']);
    }
}
