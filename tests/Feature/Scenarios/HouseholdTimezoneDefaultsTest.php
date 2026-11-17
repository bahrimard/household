<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Tanggal "hari ini" bawaan laporan keuangan mengikuti zona waktu RUMAH TANGGA (bukan UTC server), sama seperti widget
 * dasbor dan modul Aset. Di Jakarta (UTC+7), pukul 03:00 tanggal 1 April WIB masih 31 Maret UTC: neraca/dasbor/akun
 * bawaan tidak boleh melewatkan transaksi tanggal 1 April.
 */
final class HouseholdTimezoneDefaultsTest extends FeatureTestCase
{
    use ScenarioHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_laporan_bawaan_memakai_tanggal_hari_ini_di_zona_waktu_rumah_tangga(): void
    {
        Carbon::setTestNow('2026-03-31 20:00:00');   // = 2026-04-01 03:00 WIB
        $owner = World::user('Pemilik Jakarta');
        $this->actingAs($owner)->post('/households', ['name' => 'Rumah Jakarta', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta'])->assertRedirect();
        $h = (string) DB::table('households')->value('id');
        $this->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1'])->assertSessionHasNoErrors();
        $bank = $this->acc($h, '1210');
        $this->post('/finance/transactions', ['type' => 'income', 'occurred_on' => '2026-04-01', 'description' => 'Gaji April', 'amount' => '8000000', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h, '4100'), 'post' => '1'])->assertSessionHasNoErrors();

        // Dasbor utama (widget) sudah memakai bulan April WIB.
        $this->get('/')->assertOk()->assertSee('Rp 8.000.000');
        // Dasbor keuangan, neraca, laba rugi, neraca saldo, dan daftar akun bawaan harus konsisten dengan widget.
        $this->get('/finance')->assertOk()->assertSee('Rp 8.000.000');
        $this->get('/finance/reports/balance-sheet')->assertOk()->assertSee('Rp 8.000.000');
        $this->get('/finance/reports/income-statement')->assertOk()->assertSee('Rp 8.000.000');
        $this->get('/finance/reports/trial-balance')->assertOk()->assertSee('8.000.000');
        $this->get('/finance/accounts')->assertOk()->assertSee('8.000.000');
        $this->get('/finance/reports/ledger/'.$bank.'?format=csv')->assertOk();

        // API: tanggal bawaan sama.
        $this->forgetAuth();
        Sanctum::actingAs($owner, ['*']);
        $headers = ['X-Household-Id' => $h];
        $this->getJson('/api/v1/finance/reports/balance-sheet', $headers)->assertOk()->assertJsonPath('data.total_assets', '8000000.0000');
        $this->getJson('/api/v1/finance/accounts', $headers)->assertOk();

        // Tanggal bawaan pada formulir juga tanggal WIB (1 April), bukan tanggal UTC (31 Maret).
        $this->forgetAuth();
        $this->actingAs($owner)->get('/finance/transactions/create')->assertOk()->assertSee('name="occurred_on"', false)->assertSee('value="2026-04-01"', false)->assertDontSee('value="2026-03-31"', false);
        $this->get('/assets/create')->assertOk()->assertSee('value="2026-04-01"', false)->assertDontSee('value="2026-03-31"', false);
        $this->get('/activities/create')->assertOk()->assertSee('value="2026-04-01"', false)->assertDontSee('value="2026-03-31"', false);
    }
}
