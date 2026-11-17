<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Family\Application\MemberService;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Application\SavedReportService;
use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Data\ReportLink;
use App\Modules\Reporting\Models\ReportDefinition;
use App\Shared\Domain\DomainRuleViolation;
use App\Shared\Support\NavRegistry;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\World;

final class ReportsTest extends ReportingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StaticReportProvider::$links = [
            new ReportLink('family.directory', 'Direktori rumah tangga', 'Daftar anggota', 'household.show', 'household.view', 'Keluarga'),
            new ReportLink('family.admin', 'Laporan pengelola', 'Khusus pengelola', 'family.index', 'household.manage', 'Keluarga'),
            new ReportLink('ghost.report', 'Laporan hantu', 'Rute tidak ada', 'rute.tidak.ada', 'household.view', 'Hantu'),
        ];
        $this->app->tag([StaticReportProvider::class], ReportProvider::TAG);
    }

    /** @return array{owner: User, member: User, admin: User, household: Household} */
    private function family(): array
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);

        return ['owner' => $owner, 'household' => $household,
            'member' => World::member($household, $owner, 'member', 'Anggota Biasa'),
            'admin' => World::member($household, $owner, 'admin', 'Admin')];
    }

    public function test_hub_laporan_difilter_menurut_izin_pengguna(): void
    {
        ['member' => $member, 'admin' => $admin] = $this->family();

        $this->web($member)->get('/reports')->assertOk()
            ->assertSee('Direktori rumah tangga')->assertDontSee('Laporan pengelola')->assertDontSee('Laporan hantu');
        $this->web($admin)->get('/reports')->assertOk()
            ->assertSee('Direktori rumah tangga')->assertSee('Laporan pengelola')->assertDontSee('Laporan hantu');
    }

    public function test_provider_laporan_yang_error_dilewati(): void
    {
        ['member' => $member] = $this->family();
        $this->app->tag([ExplodingReportProvider::class], ReportProvider::TAG);

        $this->web($member)->get('/reports')->assertOk()->assertSee('Direktori rumah tangga');
    }

    public function test_peran_child_dan_external_tidak_dapat_membuka_hub(): void
    {
        ['owner' => $owner, 'household' => $household] = $this->family();
        $child = World::member($household, $owner, 'child', 'Anak');
        $external = World::member($household, $owner, 'external', 'Luar');

        $this->web($child)->get('/reports')->assertForbidden();
        $this->web($external)->get('/reports')->assertForbidden();
        app('auth')->forgetGuards();
        $this->get('/reports')->assertRedirect('/login');
    }

    public function test_menyimpan_laporan_pribadi_dan_membukanya_dengan_parameter(): void
    {
        ['member' => $member] = $this->family();

        $this->web($member)->post('/reports/saved', [
            'name' => 'Direktori Bulanan', 'report_key' => 'family.directory', 'parameters' => "period=2026-11\nformat=ringkas", 'visibility' => 'personal',
        ])->assertRedirect(route('reports.index'))->assertSessionHasNoErrors();

        $definition = ReportDefinition::query()->firstOrFail();
        $this->assertEquals(['period' => '2026-11', 'format' => 'ringkas'], $definition->parameters);

        $this->web($member)->get('/reports')->assertSee('Direktori Bulanan');
        $this->web($member)->get('/reports/saved/'.$definition->id)->assertOk()
            ->assertSee('Direktori Bulanan')->assertSee('format=ringkas', false)->assertSee('period=2026-11', false);
    }

    public function test_laporan_pribadi_tidak_terlihat_orang_lain_tetapi_laporan_rumah_tangga_terlihat(): void
    {
        ['owner' => $owner, 'member' => $member, 'admin' => $admin] = $this->family();
        $this->web($member)->post('/reports/saved', ['name' => 'Rahasia Anggota', 'report_key' => 'family.directory', 'visibility' => 'personal']);
        $this->web($member)->post('/reports/saved', ['name' => 'Untuk Semua', 'report_key' => 'family.directory', 'visibility' => 'household']);
        $private = ReportDefinition::query()->where('name', 'Rahasia Anggota')->firstOrFail();
        $shared = ReportDefinition::query()->where('name', 'Untuk Semua')->firstOrFail();

        $this->web($admin)->get('/reports')->assertSee('Untuk Semua')->assertDontSee('Rahasia Anggota');
        $this->web($admin)->get('/reports/saved/'.$private->id)->assertForbidden();
        $this->web($admin)->get('/reports/saved/'.$shared->id)->assertOk();
        $this->assertNotNull($owner);
    }

    public function test_hanya_pembuat_yang_dapat_menghapus_laporan_tersimpan(): void
    {
        ['member' => $member, 'admin' => $admin] = $this->family();
        $this->web($member)->post('/reports/saved', ['name' => 'Milik Anggota', 'report_key' => 'family.directory', 'visibility' => 'household']);
        $definition = ReportDefinition::query()->firstOrFail();

        $this->web($admin)->delete('/reports/saved/'.$definition->id)->assertForbidden();
        $this->assertSame(1, ReportDefinition::query()->count());

        $this->web($member)->delete('/reports/saved/'.$definition->id)->assertRedirect(route('reports.index'));
        $this->assertSame(0, ReportDefinition::query()->count());
    }

    public function test_laporan_tersimpan_rumah_tangga_lain_tidak_dapat_diakses_idor(): void
    {
        ['member' => $member] = $this->family();
        $this->web($member)->post('/reports/saved', ['name' => 'Milik A', 'report_key' => 'family.directory', 'visibility' => 'household']);
        $definition = ReportDefinition::query()->firstOrFail();

        $stranger = World::user('Orang Lain');
        $otherHousehold = World::household($stranger, ['name' => 'Rumah Lain']);

        $this->web($stranger, $otherHousehold->id)->get('/reports/saved/'.$definition->id)->assertNotFound();
        $this->web($stranger, $otherHousehold->id)->delete('/reports/saved/'.$definition->id)->assertNotFound();
        $this->assertSame(1, ReportDefinition::query()->count());
    }

    public function test_tidak_dapat_menyimpan_laporan_yang_tidak_diizinkan_atau_tidak_ada(): void
    {
        ['member' => $member] = $this->family();

        $this->web($member)->post('/reports/saved', ['name' => 'X', 'report_key' => 'family.admin', 'visibility' => 'personal'])->assertSessionHasErrors('report_key');
        $this->web($member)->post('/reports/saved', ['name' => 'X', 'report_key' => 'tidak.ada', 'visibility' => 'personal'])->assertSessionHasErrors('report_key');
        $this->web($member)->post('/reports/saved', ['name' => 'X', 'report_key' => 'family.directory', 'visibility' => 'publik'])->assertSessionHasErrors('visibility');
        $this->assertSame(0, ReportDefinition::query()->count());
    }

    public function test_laporan_tersimpan_diotorisasi_ulang_saat_dibuka(): void
    {
        ['owner' => $owner, 'household' => $household, 'admin' => $admin] = $this->family();
        $this->web($admin)->post('/reports/saved', ['name' => 'Pengelola', 'report_key' => 'family.admin', 'visibility' => 'household']);
        $definition = ReportDefinition::query()->firstOrFail();
        $this->web($admin)->get('/reports/saved/'.$definition->id)->assertOk();

        // Admin diturunkan menjadi member: izin household.manage hilang, jadi laporan tidak lagi dapat dibuka.
        $memberId = DB::table('household_members')->where('person_id', World::personId($admin))->value('id');
        app(MemberService::class)->changeRole($household->id, $memberId, 'member', $owner->id, 'owner');

        $this->web($admin)->get('/reports/saved/'.$definition->id)->assertForbidden();
        $this->web($admin)->get('/reports')->assertDontSee('Pengelola');
    }

    /** @return array<string, array{string}> */
    public static function invalidParameters(): array
    {
        return [
            'tanpa sama dengan' => ['periode'],
            'kunci huruf besar' => ['Periode=1'],
            'kunci berawalan angka' => ['1a=1'],
            'nilai terlalu panjang' => ['a='.str_repeat('x', 201)],
        ];
    }

    #[DataProvider('invalidParameters')]
    public function test_parameter_tidak_valid_ditolak(string $text): void
    {
        $this->expectException(DomainRuleViolation::class);
        SavedReportService::parseParameters($text);
    }

    public function test_terlalu_banyak_parameter_ditolak(): void
    {
        $lines = implode("\n", array_map(fn ($i) => "k{$i}=v", range(1, SavedReportService::MAX_PARAMETERS + 1)));
        $this->expectException(DomainRuleViolation::class);
        SavedReportService::parseParameters($lines);
    }

    public function test_navigasi_pencarian_laporan_dan_pengaturan_terdaftar(): void
    {
        $items = app(NavRegistry::class)->all();

        $this->assertSame(99, $items['settings']['order']);
        $this->assertSame('reports.view', $items['reports']['permission']);
        $this->assertSame('search.index', $items['search']['route']);
    }

    public function test_hub_pengaturan_menautkan_akun_rumah_tangga_integrasi_dan_laporan(): void
    {
        ['member' => $member, 'household' => $household, 'owner' => $owner] = $this->family();
        $child = World::member($household, $owner, 'child', 'Anak');

        $this->web($member)->get('/settings')->assertOk()
            ->assertSee('Buka pengaturan akun')->assertSee('Buka pengaturan rumah tangga')
            ->assertSee(route('settings.integrations'), false)->assertSee('Laporan tersimpan');

        // Anak: akun, rumah tangga, integrasi; tanpa laporan.
        $this->web($child)->get('/settings')->assertOk()->assertSee(route('settings.integrations'), false)->assertDontSee('Laporan tersimpan');
        app('auth')->forgetGuards();
        $this->get('/settings')->assertRedirect('/login');
    }

    public function test_pengguna_tanpa_rumah_tangga_tetap_dapat_membuka_pengaturan(): void
    {
        $loner = World::user('Sendiri');

        $this->web($loner)->get('/settings')->assertOk()->assertSee('Buka pengaturan akun')->assertDontSee('Buka pengaturan rumah tangga');
    }
}
