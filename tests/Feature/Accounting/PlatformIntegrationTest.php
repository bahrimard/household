<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Application\CounterpartyService;
use App\Modules\Accounting\Models\Transaction;
use App\Modules\Accounting\Models\TransactionAttachment;
use App\Modules\Identity\Application\AccountLifecycle;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\NavRegistry;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class PlatformIntegrationTest extends FeatureTestCase
{
    use FinanceFixtures;

    public function test_izin_keuangan_diberikan_sesuai_peran(): void
    {
        $expected = [
            'finance.view' => ['owner', 'admin', 'member'], 'finance.record' => ['owner', 'admin', 'member'], 'finance.post' => ['owner', 'admin', 'member'],
            'finance.approve' => ['owner', 'admin'], 'finance.manage_accounts' => ['owner', 'admin'], 'finance.import' => ['owner', 'admin', 'member'],
            'finance.export' => ['owner', 'admin', 'member'], 'finance.close_period' => ['owner', 'admin'],
        ];
        foreach ($expected as $permission => $roles) {
            $actual = DB::table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('p.key', $permission)->pluck('r.key')->sort()->values()->all();
            $this->assertSame(collect($roles)->sort()->values()->all(), $actual, $permission);
        }
        $this->assertSame(0, DB::table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.key', 'like', 'finance.%')->whereIn('r.key', ['child', 'external'])->count());
    }

    public function test_navigasi_widget_laporan_dan_pencarian_terdaftar(): void
    {
        $nav = app(NavRegistry::class)->all();
        $this->assertSame(['label' => 'Keuangan', 'route' => 'finance.index', 'order' => 30, 'permission' => 'finance.view', 'match' => 'finance.*'], $nav['finance']);

        $this->assertNotEmpty(array_filter(iterator_to_array(app()->tagged(DashboardWidget::TAG), false), fn ($w) => str_contains($w::class, 'FinanceDashboardWidget')));
        $this->assertNotEmpty(array_filter(iterator_to_array(app()->tagged(SearchProvider::TAG), false), fn ($w) => str_contains($w::class, 'FinanceSearchProvider')));
        $reports = collect(iterator_to_array(app()->tagged(ReportProvider::TAG), false))->flatMap(fn ($p) => $p->reports())->where('module', 'Keuangan');
        $this->assertGreaterThanOrEqual(5, $reports->count());
        foreach ($reports as $report) {
            $this->assertTrue(\Route::has($report->routeName), "rute {$report->routeName} harus ada");
            $this->assertSame('finance.view', $report->permission);
        }
    }

    public function test_widget_dasbor_hanya_untuk_yang_berizin(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $child = World::member($h, $owner, 'child');
        $this->income($h->id, $owner, $this->bank($h->id, $owner), '1000', now()->format('Y-m-d'));
        $widget = collect(iterator_to_array(app()->tagged(DashboardWidget::TAG), false))->first(fn ($w) => str_contains($w::class, 'FinanceDashboardWidget'));

        $html = $widget->render($h->id, $owner->id);
        $this->assertStringContainsString('Rp 1.000', (string) $html);
        $this->assertNull($widget->render($h->id, $child->id));
        $this->assertNull($widget->render($h->id, World::user('Orang Luar')->id));
    }

    public function test_pencarian_global_mencakup_transaksi_akun_dan_lawan_transaksi_dengan_batas_rumah_tangga(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        [$other, $hOther] = $this->ownerWithHousehold('Lain');
        $child = World::member($h, $owner, 'child');
        $bank = $this->bank($h->id, $owner);
        app(CounterpartyService::class)->create($h->id, $owner->id, ['name' => 'Toko Bangunan Makmur', 'type' => 'vendor']);
        $this->postedTx($h->id, $owner, ['type' => 'expense', 'amount' => '10', 'description' => 'Semen makmur', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5600')]);
        $this->postedTx($hOther->id, $other, ['type' => 'expense', 'amount' => '10', 'description' => 'Semen rahasia lain', 'from_account_id' => $this->bank($hOther->id, $other), 'category_account_id' => $this->acc($hOther->id, '5600')]);
        $provider = collect(iterator_to_array(app()->tagged(SearchProvider::TAG), false))->first(fn ($w) => str_contains($w::class, 'FinanceSearchProvider'));

        $types = collect($provider->search($owner->id, $h->id, 'makmur'))->pluck('type')->all();
        $this->assertContains('Transaksi', $types);
        $this->assertContains('Lawan transaksi', $types);
        $this->assertSame([], $provider->search($owner->id, $h->id, 'rahasia'), 'data rumah tangga lain tidak bocor');
        $this->assertSame([], $provider->search($child->id, $h->id, 'makmur'), 'anak tidak berizin finance.view');
        $this->assertSame([], $provider->search($other->id, $h->id, 'makmur'), 'bukan anggota');
        $this->assertSame('Akun', $provider->search($owner->id, $h->id, 'Elektronik')[0]->type);
        $this->assertSame([], $provider->search($owner->id, $h->id, '%_\\'), 'wildcard LIKE dinetralkan');
    }

    public function test_ekspor_data_pribadi_mencakup_transaksi_yang_dibuat_pengguna(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $member = World::member($h, $owner, 'member');
        $bank = $this->bank($h->id, $owner);
        $this->draftTx($h->id, $member, ['type' => 'expense', 'amount' => '77', 'description' => 'Pengeluaran Siti', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100')]);
        $this->income($h->id, $owner, $bank, '5');
        $exporter = collect(iterator_to_array(app()->tagged(PersonalDataExporter::TAG), false))->first(fn ($e) => $e->key() === 'accounting');

        $data = $exporter->export($member->id);

        $this->assertCount(1, $data['transactions_created']);
        $this->assertSame('Pengeluaran Siti', $data['transactions_created'][0]->description);
        $this->assertSame([], $exporter->export(World::user('Tidak Punya')->id)['transactions_created']);
    }

    public function test_anonimisasi_pengguna_membersihkan_catatan_draf_tetapi_tidak_mengubah_jurnal_posted(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $member = World::member($h, $owner, 'member');
        $bank = $this->bank($h->id, $owner);
        $draft = $this->draftTx($h->id, $member, ['type' => 'expense', 'amount' => '10', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100'), 'notes' => 'Catatan pribadi sensitif']);
        $posted = $this->postedTx($h->id, $member, ['type' => 'expense', 'amount' => '20', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100'), 'notes' => 'Catatan di transaksi posted']);
        TransactionAttachment::query()->create(['household_id' => $h->id, 'transaction_id' => $draft->id, 'disk' => 'local', 'path' => 'x/y.png', 'original_name' => 'nama-pribadi.png', 'mime_type' => 'image/png', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'uploaded_by' => $member->id]);

        app(AccountLifecycle::class)->anonymize(User::query()->findOrFail($member->id));

        $this->assertNull(Transaction::query()->findOrFail($draft->id)->notes);
        $this->assertSame('lampiran', TransactionAttachment::query()->firstOrFail()->original_name);
        $this->assertSame('Catatan di transaksi posted', Transaction::query()->findOrFail($posted->transactionId)->notes, 'transaksi posted immutable');
        $this->assertSame('20.0000', $this->net($this->acc($h->id, '5100')));
        $this->assertSame(2, DB::table('journal_lines')->where('journal_entry_id', $posted->journalEntryId)->count());
    }
}
