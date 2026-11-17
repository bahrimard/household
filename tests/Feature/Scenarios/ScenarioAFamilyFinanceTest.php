<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Assets\Models\Asset;
use App\Modules\Family\Models\Household;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * PRD §19.4 Skenario A, penuh lewat HTTP: rumah tangga → undang pasangan → rekening + saldo awal → gaji → belanja →
 * beli peralatan → daftarkan sebagai aset → neraca, dasbor, dan penelusuran ke jurnal.
 */
final class ScenarioAFamilyFinanceTest extends FeatureTestCase
{
    use ScenarioHelpers;

    public function test_skenario_a_penuh_lewat_http(): void
    {
        Mail::fake();
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $month = now('Asia/Jakarta')->format('Y-m');

        // 1. Pengguna membuat rumah tangga.
        $suami = World::user('Budi Suami', 'budi.suami@example.test');
        $this->actingAs($suami)->post('/households', ['name' => 'Keluarga Budi', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta'])->assertRedirect(route('dashboard'));
        $h = (string) DB::table('households')->where('name', 'Keluarga Budi')->value('id');
        $suamiPerson = World::personId($suami);

        // 2. Mengundang pasangan lewat email dengan usulan relasi "pasangan"; pasangan menerima dan mengonfirmasi relasi.
        $this->post('/household/invitations', [
            'email' => 'Siti.Istri@Example.test', 'role_key' => 'member',
            'relationship' => $this->spouseTypeId().'|from', 'relationship_person_id' => $suamiPerson,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $token = $this->invitationTokenSentTo('siti.istri@example.test');

        $this->forgetAuth();
        $istri = World::user('Siti Istri', 'siti.istri@example.test');
        $this->actingAs($istri)->get('/invitations/'.$token)->assertOk()->assertSee('Keluarga Budi')->assertSee('Anda diusulkan sebagai');
        $this->post('/invitations/'.$token.'/accept', ['confirm_relationship' => '1'])->assertRedirect(route('dashboard'));
        $istriPerson = World::personId($istri);

        $this->assertSame('member', DB::table('household_members as hm')->join('roles as r', 'r.id', '=', 'hm.role_id')
            ->where('hm.household_id', $h)->where('hm.person_id', $istriPerson)->where('hm.status', 'active')->value('r.key'));
        $rel = DB::table('relationships')->where('relationship_type_id', $this->spouseTypeId())->get();
        $this->assertCount(1, $rel);
        $this->assertSame('confirmed', $rel[0]->verification_status);
        $this->assertSame('active', $rel[0]->status);
        $this->assertEqualsCanonicalizing([$suamiPerson, $istriPerson], [$rel[0]->from_person_id, $rel[0]->to_person_id]);
        // Undangan tidak dapat dipakai ulang.
        $this->post('/invitations/'.$token.'/accept')->assertSessionHasErrors();

        // 3. Rekening bank dan saldo awal.
        $this->forgetAuth();
        $this->actingAs($suami)->post('/finance/accounts', [
            'code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1',
        ])->assertRedirect(route('finance.accounts.index'));
        $bank = $this->acc($h, '1210');
        $this->assertNotSame('', $bank);
        $this->post('/finance/opening-balance', ['date' => $today, 'balances' => [$bank => '20000000']])->assertRedirect();

        // 4. Gaji, belanja, dan pembelian peralatan.
        $this->post('/finance/transactions', [
            'type' => 'income', 'occurred_on' => $today, 'description' => 'Gaji bulan ini', 'amount' => '12000000',
            'to_account_id' => $bank, 'category_account_id' => $this->acc($h, '4100'), 'post' => '1',
        ])->assertRedirect();
        $this->post('/finance/transactions', [
            'type' => 'expense', 'occurred_on' => $today, 'description' => 'Belanja bulanan', 'amount' => '1750000',
            'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'post' => '1',
        ])->assertRedirect();
        $this->post('/finance/transactions', [
            'type' => 'purchase', 'occurred_on' => $today, 'description' => 'Mesin cuci', 'amount' => '4500000',
            'from_account_id' => $bank, 'to_account_id' => $this->acc($h, '1510'), 'post' => '1',
        ])->assertRedirect();
        $txId = (string) DB::table('transactions')->where('household_id', $h)->where('description', 'Mesin cuci')->value('id');

        // 5. "Daftarkan sebagai aset" dari detail transaksi.
        $this->get('/finance/transactions/'.$txId)->assertOk()->assertSee('Daftarkan sebagai aset');
        $this->get('/assets/create?mode=register&transaction='.$txId)->assertOk()->assertSee('Mesin cuci');
        $before = app(ReportService::class)->balanceSheet($h, $today);
        $journalsBefore = DB::table('journal_entries')->where('household_id', $h)->count();
        $this->post('/assets/register', ['transaction_id' => $txId, 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'), 'name' => 'Mesin cuci Sharp'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $asset = Asset::query()->where('household_id', $h)->firstOrFail();
        $this->get('/finance/transactions/'.$txId)->assertOk()->assertSee($asset->id)->assertDontSee('Daftarkan sebagai aset');

        // 6. Neraca: aset bersih, tidak ada beban ganda, tidak ada jurnal baru.
        $this->assertSame($journalsBefore, DB::table('journal_entries')->where('household_id', $h)->count());
        $bs = app(ReportService::class)->balanceSheet($h, $today);
        $this->assertSame($before['total_assets'], $bs['total_assets']);
        $this->assertSame('25750000.0000', collect($bs['assets'])->firstWhere('code', '1210')['own']);
        $this->assertSame('4500000.0000', collect($bs['assets'])->firstWhere('code', '1510')['own']);
        $this->assertSame('30250000.0000', $bs['total_assets']);
        $this->assertSame('30250000.0000', $bs['net_worth']);
        $this->assertSame('10250000.0000', $bs['current_earnings']);
        $this->assertTrue($bs['balanced']);
        $is = app(ReportService::class)->incomeStatement($h, $month.'-01', now('Asia/Jakarta')->endOfMonth()->format('Y-m-d'));
        $this->assertSame('1750000.0000', $is['total_expenses'], 'pembelian aset tidak boleh menjadi beban');
        $this->assertSame('12000000.0000', $is['total_income']);

        // 7. Halaman neraca, dasbor keuangan, dasbor utama konsisten.
        $this->get('/finance/reports/balance-sheet?date='.$today)->assertOk()->assertSee('Rp 30.250.000')->assertSee('Rp 4.500.000')->assertSee('Elektronik');
        $this->get('/finance')->assertOk()->assertSee('Rp 12.000.000')->assertSee('Rp 1.750.000')->assertSee('Rp 30.250.000');
        $dash = $this->get('/');
        $dash->assertOk()->assertSee('Keuangan bulan ini')->assertSee('Rp 12.000.000')->assertSee('Rp 1.750.000')->assertSee('Rp 30.250.000');
        $this->get('/finance/reports/trial-balance')->assertOk();

        // 8. Penelusuran laporan → buku besar → jurnal → transaksi.
        $ledger = $this->get('/finance/reports/ledger/'.$this->acc($h, '1510').'?format=csv&from='.$today.'&to='.$today)->assertOk();
        $csv = file_get_contents($ledger->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString('Mesin cuci', $csv);
        $this->assertStringContainsString('4500000', $csv);
        $this->get('/finance/reports/journal?view=monthly&date='.$today)->assertOk()->assertSee('Gaji bulan ini')->assertSee('Belanja bulanan')->assertSee('Mesin cuci')->assertSee('Saldo awal');
        $entry = DB::table('journal_entries')->where('transaction_id', $txId)->first();
        $this->assertNotNull($entry);
        $this->assertSame('4500000.0000', bcadd((string) DB::table('journal_lines')->where('journal_entry_id', $entry->id)->sum('debit'), '0', 4));

        // 9. Pasangan melihat data yang sama; anak tidak melihat keuangan.
        $this->forgetAuth();
        $this->actingAs($istri)->get('/finance')->assertOk()->assertSee('Rp 30.250.000');
        $this->get('/finance/reports/balance-sheet?date='.$today)->assertOk()->assertSee('Rp 30.250.000');
        $this->get('/assets')->assertOk()->assertSee('Mesin cuci Sharp');
        $this->get('/')->assertOk()->assertSee('Keuangan bulan ini');

        $this->forgetAuth();
        $anak = World::member(Household::query()->findOrFail($h), $suami, 'child', 'Anak Kecil');
        $this->actingAs($anak)->get('/finance')->assertForbidden();
        $this->get('/finance/transactions/'.$txId)->assertForbidden();
        $this->get('/finance/reports/balance-sheet')->assertForbidden();
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => $today, 'description' => 'Jajan', 'amount' => '1000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100')])->assertForbidden();
        $dashChild = $this->get('/');
        $dashChild->assertOk()->assertDontSee('Keuangan bulan ini')->assertDontSee('Rp 30.250.000');
    }
}
