<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Assets\Application\AssetService;
use App\Modules\Assets\Application\DepreciationRunner;
use App\Modules\Assets\Application\DisposalService;
use App\Modules\Assets\Application\ValuationService;
use App\Modules\Assets\Infrastructure\AssetsDashboardWidget;
use App\Modules\Assets\Infrastructure\AssetsDataExporter;
use App\Modules\Assets\Infrastructure\AssetsSearchProvider;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\NavRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class PlatformIntegrationTest extends FeatureTestCase
{
    use AssetFixtures;

    public function test_izin_modul_terdaftar_untuk_peran_yang_benar(): void
    {
        $expected = [
            'assets.view' => ['admin', 'child', 'member', 'owner'],
            'assets.manage' => ['admin', 'member', 'owner'],
            'assets.dispose' => ['admin', 'owner'],
            'assets.valuate' => ['admin', 'member', 'owner'],
        ];
        foreach ($expected as $permission => $roles) {
            $actual = DB::table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('p.key', $permission)->pluck('r.key')->sort()->values()->all();
            $this->assertSame($roles, $actual, $permission);
        }
        $this->assertSame(0, DB::table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.key', 'like', 'assets.%')->where('r.key', 'external')->count());
    }

    public function test_kategori_bawaan_global_tersedia(): void
    {
        $keys = DB::table('asset_categories')->whereNull('household_id')->orderBy('sort_order')->pluck('key')->all();
        $this->assertSame(['electronics', 'vehicle', 'furniture', 'property', 'land', 'jewelry', 'other'], $keys);
        $this->assertFalse((bool) DB::table('asset_categories')->where('key', 'land')->value('is_depreciable'));
        $this->assertSame(['straight_line', 'declining_balance', 'double_declining'], DB::table('depreciation_methods')->orderBy('sort_order')->pluck('code')->all());
    }

    public function test_nav_widget_pencari_laporan_dan_eksportir_terdaftar(): void
    {
        $nav = app(NavRegistry::class)->all();
        $this->assertSame(['label' => 'Aset', 'route' => 'assets.index', 'order' => 40, 'permission' => 'assets.view', 'match' => 'assets.*'], $nav['assets']);
        $this->assertTrue(collect(app()->tagged(DashboardWidget::TAG))->contains(fn ($w) => $w instanceof AssetsDashboardWidget));
        $this->assertTrue(collect(app()->tagged(SearchProvider::TAG))->contains(fn ($w) => $w instanceof AssetsSearchProvider));
        $this->assertTrue(collect(app()->tagged(PersonalDataExporter::TAG))->contains(fn ($w) => $w instanceof AssetsDataExporter));
        $reports = collect(app()->tagged(ReportProvider::TAG))->flatMap(fn ($p) => $p->reports())->pluck('key');
        $this->assertTrue($reports->contains('assets.register') && $reports->contains('assets.schedule') && $reports->contains('assets.by-category'));
        foreach (collect(app()->tagged(ReportProvider::TAG))->flatMap(fn ($p) => $p->reports())->filter(fn ($r) => str_starts_with($r->key, 'assets.')) as $link) {
            $this->assertTrue(Route::has($link->routeName), $link->routeName);
        }
    }

    public function test_widget_dasbor_menampilkan_total_dan_disembunyikan_tanpa_izin(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $external = World::member($h, $owner, 'external', 'Kerabat');
        $this->newAsset($h->id, $owner, $this->fundedBank($h->id, $owner), ['acquisition_date' => now()->subMonths(2)->format('Y-m-d')]);
        $widget = app(AssetsDashboardWidget::class);

        $html = (string) $widget->render($h->id, $owner->id);
        $this->assertStringContainsString('Aset rumah tangga', $html);
        $this->assertStringContainsString('Rp 15.000.000', $html);
        $this->assertNull($widget->render($h->id, $external->id));
        $this->assertSame(40, $widget->order());
    }

    public function test_eksportir_data_pribadi_memuat_aset_yang_dimiliki_person_pengguna(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $spouse = World::member($h, $owner, 'member', 'Ibu');
        $bank = $this->fundedBank($h->id, $owner);
        $mine = $this->newAsset($h->id, $owner, $bank, ['name' => 'Milik Ayah', 'owners' => [['person_id' => World::personId($owner), 'percent' => '100']]]);
        $this->newAsset($h->id, $owner, $bank, ['name' => 'Milik Ibu', 'owners' => [['person_id' => World::personId($spouse), 'percent' => '100']]]);
        app(ValuationService::class)->add($h->id, $owner->id, $mine->id, ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '9000000']);

        $export = app(AssetsDataExporter::class)->export($owner->id);

        $this->assertSame('assets', app(AssetsDataExporter::class)->key());
        $this->assertSame(['Milik Ayah'], array_map(fn ($r) => $r->name, $export['owned_assets']));
        $this->assertCount(1, $export['valuations_recorded']);
        $this->assertSame([], $export['maintenance_recorded']);
        $this->assertSame([], app(AssetsDataExporter::class)->export((string) World::user('Orang Asing')->id)['owned_assets']);
    }

    public function test_anonimisasi_membersihkan_teks_bebas_tanpa_menghapus_data_keuangan(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $owner);
        $asset = $this->newAsset($h->id, $owner, $bank, ['notes' => 'catatan pribadi', 'description' => 'deskripsi', 'owners' => [['person_id' => World::personId($owner), 'percent' => '100']]]);
        $private = $this->newAsset($h->id, $owner, $bank, ['name' => 'Cincin', 'description' => 'warisan nenek', 'location' => 'brankas', 'classification' => 'private', 'owners' => [['person_id' => World::personId($owner), 'percent' => '100']]]);
        app(ValuationService::class)->add($h->id, $owner->id, $asset->id, ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '1', 'source' => 'Toko X', 'notes' => 'rahasia']);
        app(DepreciationRunner::class)->run($h->id, '2024-03-31');

        event(new UserAnonymized($owner->id));

        $this->assertNull(DB::table('assets')->where('id', $asset->id)->value('notes'));
        $this->assertSame('deskripsi', DB::table('assets')->where('id', $asset->id)->value('description'), 'aset bersama tetap dapat dikenali rumah tangga');
        $row = DB::table('assets')->where('id', $private->id)->first();
        $this->assertNull($row->description);
        $this->assertNull($row->location);
        $valuation = DB::table('asset_valuations')->where('asset_id', $asset->id)->first();
        $this->assertNull($valuation->notes);
        $this->assertNull($valuation->source);
        // Jurnal dan jadwal tidak diubah (ADR-0003).
        $this->assertSame(3, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->where('status', 'posted')->count());
        $this->assertSame('30000000.0000', $this->net($this->acc($h->id, '1510')));
    }

    public function test_aksi_sensitif_tercatat_di_audit_tanpa_isi_catatan(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank, ['notes' => 'ISI-CATATAN-RAHASIA']);
        app(ValuationService::class)->add($h->id, $user->id, $asset->id, ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '8000000', 'notes' => 'JANGAN-DICATAT']);
        app(AssetService::class)->update($h->id, $user->id, $asset->id, ['location' => 'Gudang', 'notes' => 'ISI-LAIN']);
        app(DisposalService::class)->dispose($h->id, $user->id, $asset->id, ['disposed_on' => '2025-02-10', 'proceeds' => '9000000', 'proceeds_account_id' => $bank, 'notes' => 'CATATAN-JUAL']);

        $actions = DB::table('audit_logs')->where('household_id', $h->id)->where('action', 'like', 'assets.%')->pluck('action')->all();
        foreach (['assets.asset.acquired', 'assets.valuation.recorded', 'assets.asset.updated', 'assets.asset.disposed'] as $expected) {
            $this->assertContains($expected, $actions);
        }
        $metadata = DB::table('audit_logs')->where('household_id', $h->id)->where('action', 'like', 'assets.%')->pluck('metadata')->implode(' ');
        foreach (['ISI-CATATAN-RAHASIA', 'JANGAN-DICATAT', 'ISI-LAIN', 'CATATAN-JUAL'] as $secret) {
            $this->assertStringNotContainsString($secret, $metadata);
        }
    }

    public function test_nama_aset_privat_tidak_masuk_buku_besar_atau_audit(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank, ['name' => 'Berlian Rahasia', 'category_id' => $this->categoryId('jewelry'), 'classification' => 'private', 'owners' => [['person_id' => World::personId($user), 'percent' => '100']]]);
        app(DisposalService::class)->dispose($h->id, $user->id, $asset->id, ['disposed_on' => '2025-02-10', 'proceeds' => '20000000', 'proceeds_account_id' => $bank]);

        $ledger = DB::table('transactions')->where('household_id', $h->id)->pluck('description')->implode(' ')
            .DB::table('journal_entries')->where('household_id', $h->id)->pluck('description')->implode(' ')
            .DB::table('journal_lines')->where('household_id', $h->id)->pluck('memo')->implode(' ')
            .DB::table('audit_logs')->where('household_id', $h->id)->pluck('metadata')->implode(' ');
        $this->assertStringNotContainsString('Berlian', $ledger);
        $this->assertStringContainsString('aset privat', $ledger);
    }
}
