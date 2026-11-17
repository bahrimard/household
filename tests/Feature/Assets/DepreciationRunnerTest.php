<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Accounting\Application\PeriodService;
use App\Modules\Assets\Application\DepreciationRunner;
use App\Modules\Assets\Models\Asset;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;

final class DepreciationRunnerTest extends FeatureTestCase
{
    use AssetFixtures;

    public function test_posting_penyusutan_jatuh_tempo_dengan_jurnal_yang_benar(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);

        $report = app(DepreciationRunner::class)->run($h->id, '2024-03-31');

        $this->assertSame(['assets' => 1, 'posted' => 3, 'skipped' => 0, 'details' => []], $report);
        $rows = DB::table('depreciation_schedules')->where('asset_id', $asset->id)->orderBy('period_no')->get();
        $this->assertSame(3, $rows->where('status', 'posted')->count());
        $this->assertSame(57, $rows->where('status', 'scheduled')->count());
        $first = $rows->first();
        $this->assertNotNull($first->journal_entry_id);
        $this->assertNotNull($first->posted_at);

        // Dr 5830 Beban Penyusutan / Cr 1590 Akumulasi, tanggal = akhir periode.
        $entry = DB::table('journal_entries')->where('id', $first->journal_entry_id)->first();
        $this->assertSame('2024-01-31', substr((string) $entry->entry_date, 0, 10));
        $lines = DB::table('journal_lines')->where('journal_entry_id', $first->journal_entry_id)->get()->keyBy('account_id');
        $this->assertSame('225000.0000', bcadd((string) $lines[$this->acc($h->id, '5830')]->debit, '0', 4));
        $this->assertSame('225000.0000', bcadd((string) $lines[$this->acc($h->id, '1590')]->credit, '0', 4));
        $this->assertSame('adjustment', DB::table('transactions')->where('id', $entry->transaction_id)->value('type'));
        $this->assertSame('675000.0000', $this->net($this->acc($h->id, '5830')));
        $this->assertSame('-675000.0000', $this->net($this->acc($h->id, '1590')));
    }

    public function test_menjalankan_ulang_tidak_menggandakan_jurnal(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $this->newAsset($h->id, $user, $bank);
        $runner = app(DepreciationRunner::class);

        $runner->run($h->id, '2024-06-30');
        $again = $runner->run($h->id, '2024-06-30');

        $this->assertSame(0, $again['posted']);
        $this->assertSame(6, DB::table('transactions')->where('household_id', $h->id)->where('type', 'adjustment')->count());
        $this->assertSame('1350000.0000', $this->net($this->acc($h->id, '5830')));

        $more = $runner->run($h->id, '2024-08-31');
        $this->assertSame(2, $more['posted']);
    }

    public function test_posting_satu_baris_dua_kali_berurutan_aman_seperti_proses_paralel(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        $rowId = (string) DB::table('depreciation_schedules')->where('asset_id', $asset->id)->where('period_no', 1)->value('id');
        $runner = app(DepreciationRunner::class);

        $this->assertSame('posted', $runner->postRow($rowId));
        $this->assertSame('noop', $runner->postRow($rowId));
        $this->assertSame(1, DB::table('transactions')->where('household_id', $h->id)->where('type', 'adjustment')->count());
    }

    public function test_periode_terkunci_dilewati_ditandai_dan_dilaporkan_lalu_dicoba_ulang(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        $periods = app(PeriodService::class);
        $period = $periods->create($h->id, $user->id, 'Februari 2024', '2024-02-01', '2024-02-29');
        $periods->close($h->id, $period->id, $user->id);

        $report = app(DepreciationRunner::class)->run($h->id, '2024-03-31');

        $this->assertSame(2, $report['posted']);          // Jan dan Mar
        $this->assertSame(1, $report['skipped']);
        $this->assertSame(2, $report['details'][0]['period_no']);
        $this->assertSame('2024-02-29', $report['details'][0]['period_end']);
        $this->assertStringContainsString('ditutup', $report['details'][0]['reason']);
        $row = DB::table('depreciation_schedules')->where('asset_id', $asset->id)->where('period_no', 2)->first();
        $this->assertSame('scheduled', $row->status);
        $this->assertNotNull($row->skip_reason);

        // Setelah periode dibuka kembali, run berikutnya memposting baris yang tertunda.
        $periods->reopen($h->id, $period->id, $user->id);
        $retry = app(DepreciationRunner::class)->run($h->id, '2024-03-31');
        $this->assertSame(1, $retry['posted']);
        $row = DB::table('depreciation_schedules')->where('asset_id', $asset->id)->where('period_no', 2)->first();
        $this->assertSame('posted', $row->status);
        $this->assertNull($row->skip_reason);
    }

    public function test_periode_terkunci_permanen_dilewati_tanpa_menghentikan_aset_lain(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $a = $this->newAsset($h->id, $user, $bank);
        $b = $this->newAsset($h->id, $user, $bank, ['name' => 'Tablet', 'acquisition_date' => '2024-03-01', 'depreciation_start' => '2024-03-01']);
        $this->lockMonth($h->id, $user, '2024-01-01', '2024-01-31');

        $report = app(DepreciationRunner::class)->run($h->id, '2024-03-31');

        $this->assertSame(1, $report['skipped']);
        $this->assertSame($a->id, $report['details'][0]['asset_id']);
        $this->assertStringContainsString('terkunci', $report['details'][0]['reason']);
        $this->assertSame(1, DB::table('depreciation_schedules')->where('asset_id', $b->id)->where('status', 'posted')->count());
        $this->assertSame(2, DB::table('depreciation_schedules')->where('asset_id', $a->id)->where('status', 'posted')->count());
    }

    public function test_aset_yang_sudah_dilepas_tidak_disusutkan_lagi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        Asset::query()->whereKey($asset->id)->update(['status' => 'sold']);

        $report = app(DepreciationRunner::class)->run($h->id, '2030-12-31');

        $this->assertSame(0, $report['posted']);
        $this->assertSame(0, DB::table('transactions')->where('household_id', $h->id)->where('type', 'adjustment')->count());
    }

    public function test_run_hanya_untuk_rumah_tangga_yang_diminta(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [$other, $h2] = $this->ownerWithHousehold('Pemilik Lain');
        $this->newAsset($h->id, $user, $this->fundedBank($h->id, $user));
        $this->newAsset($h2->id, $other, $this->fundedBank($h2->id, $other));

        app(DepreciationRunner::class)->run($h->id, '2024-02-29');
        $this->assertSame(2, DB::table('depreciation_schedules')->where('household_id', $h->id)->where('status', 'posted')->count());
        $this->assertSame(0, DB::table('depreciation_schedules')->where('household_id', $h2->id)->where('status', 'posted')->count());

        app(DepreciationRunner::class)->run(null, '2024-02-29');
        $this->assertSame(2, DB::table('depreciation_schedules')->where('household_id', $h2->id)->where('status', 'posted')->count());
    }

    public function test_perintah_artisan_terdaftar_dan_berjalan(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $this->newAsset($h->id, $user, $this->fundedBank($h->id, $user));

        $this->artisan('assets:run-depreciation', ['--date' => '2024-04-30', '--household' => $h->id])
            ->expectsOutputToContain('diposting: 4')
            ->assertSuccessful();
        $this->artisan('assets:run-depreciation', ['--date' => 'bukan-tanggal'])->assertFailed();
    }

    public function test_penyusutan_dijadwalkan_bulanan(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'assets:run-depreciation'));

        $this->assertCount(1, $events);
        $this->assertSame('0 2 1 * *', $events->first()->expression);
    }

    public function test_aset_tidak_disusutkan_melewati_residu_setelah_seluruh_umur(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $asset = $this->newAsset($h->id, $user, $this->fundedBank($h->id, $user), ['useful_life_months' => 12, 'salvage_value' => '3000000']);

        app(DepreciationRunner::class)->run($h->id, '2035-01-01');

        $this->assertSame('12000000.0000', $this->net($this->acc($h->id, '5830')));
        $this->assertSame('12000000.0000', bcmul($this->net($this->acc($h->id, '1590')), '-1', 4));
        $this->assertSame(12, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->where('status', 'posted')->count());
    }
}
