<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Application\AccountService;
use App\Modules\Accounting\Application\ChartSeeder;
use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountRevision;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class ChartOfAccountsTest extends FeatureTestCase
{
    use FinanceFixtures;

    public function test_rumah_tangga_baru_mendapat_coa_bawaan_hierarkis(): void
    {
        [, $h] = $this->ownerWithHousehold();

        $accounts = Account::query()->where('household_id', $h->id)->get()->keyBy('code');
        $this->assertCount(count(ChartSeeder::DEFAULT), $accounts);

        foreach (['1000', '2000', '3000', '4000', '5000'] as $group) {
            $this->assertFalse($accounts[$group]->is_postable, "{$group} harus grup non-postable");
            $this->assertNull($accounts[$group]->parent_id);
        }
        $this->assertSame($accounts['1000']->id, $accounts['1510']->parent_id);
        $this->assertSame($accounts['5000']->id, $accounts['5810']->parent_id);
        foreach (['1100', '1200', '1300'] as $cash) {
            $this->assertTrue($accounts[$cash]->is_cash);
        }
        foreach (['1400', '1500', '1510', '2100', '3100', '4100', '5100'] as $code) {
            $this->assertFalse($accounts[$code]->is_cash);
            $this->assertTrue($accounts[$code]->is_postable);
        }
        $this->assertSame('asset', $accounts['1510']->type);
        $this->assertSame('liability', $accounts['2300']->type);
        $this->assertSame('equity', $accounts['3100']->type);
        $this->assertSame('income', $accounts['4300']->type);
        $this->assertSame('expense', $accounts['5800']->type);
        $this->assertSame('IDR', trim($accounts['1100']->currency));
    }

    public function test_seeder_idempoten(): void
    {
        [, $h] = $this->ownerWithHousehold();
        $before = Account::query()->where('household_id', $h->id)->count();

        $this->assertSame(0, app(ChartSeeder::class)->seed($h->id, 'IDR'));
        $this->assertSame($before, Account::query()->where('household_id', $h->id)->count());
    }

    public function test_coa_terpisah_per_rumah_tangga_dengan_mata_uang_dasar_sendiri(): void
    {
        [$a, $hA] = $this->ownerWithHousehold('Pemilik A');
        $b = World::user('Pemilik B');
        $hB = World::household($b, ['name' => 'Rumah USD', 'base_currency' => 'USD']);

        $this->assertNotSame($this->acc($hA->id, '1100'), $this->acc($hB->id, '1100'));
        $this->assertSame('USD', trim((string) DB::table('accounts')->where('id', $this->acc($hB->id, '1100'))->value('currency')));
    }

    public function test_ensure_account_idempoten_dan_menghormati_induk(): void
    {
        [, $h] = $this->ownerWithHousehold();
        $directory = app(AccountDirectory::class);

        $first = $directory->ensureAccount($h->id, '1590', 'Akumulasi Penyusutan', 'asset', '1000', isContra: true);
        $second = $directory->ensureAccount($h->id, '1590', 'Nama Lain', 'asset', '1500');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('Akumulasi Penyusutan', $second->name);
        $this->assertTrue($first->isContra);
        $this->assertSame($this->acc($h->id, '1000'), $first->parentId);
        $this->assertSame(1, Account::query()->where('household_id', $h->id)->where('code', '1590')->count());

        $expense = $directory->ensureAccount($h->id, '5830', 'Beban Penyusutan', 'expense', '5000');
        $gain = $directory->ensureAccount($h->id, '4910', 'Laba Penjualan Aset', 'income', '4000');
        $loss = $directory->ensureAccount($h->id, '5840', 'Rugi Penjualan Aset', 'expense', '5000');
        $this->assertSame($this->acc($h->id, '5000'), $expense->parentId);
        $this->assertSame('income', $gain->type);
        $this->assertSame($this->acc($h->id, '5000'), $loss->parentId);
    }

    public function test_ensure_account_menolak_tipe_berbeda_atau_induk_bertipe_lain(): void
    {
        [, $h] = $this->ownerWithHousehold();
        $directory = app(AccountDirectory::class);

        try {
            $directory->ensureAccount($h->id, '5100', 'Makanan', 'asset');
            $this->fail('tipe berbeda seharusnya ditolak');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(DomainRuleViolation::class);
        $directory->ensureAccount($h->id, '1599', 'Salah induk', 'asset', '5000');
    }

    public function test_direktori_akun_membatasi_ke_rumah_tangga_dan_menyaring_postable(): void
    {
        [, $h] = $this->ownerWithHousehold();
        [, $other] = $this->ownerWithHousehold('Lain');
        $directory = app(AccountDirectory::class);
        $otherAccount = $this->acc($other->id, '1100');

        $this->assertNull($directory->find($h->id, $otherAccount));
        $this->assertNotNull($directory->findByCode($h->id, '1100'));
        $this->assertNull($directory->findByCode($h->id, '9999'));

        $postableAssets = $directory->postableAccounts($h->id, 'asset');
        $codes = array_map(fn ($a) => $a->code, $postableAssets);
        $this->assertNotContains('1000', $codes);
        $this->assertContains('1510', $codes);
        $this->assertNotContains('5100', $codes);
    }

    public function test_buat_akun_dengan_induk_dan_validasi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(AccountService::class);

        $acct = $svc->create($h->id, $user->id, ['code' => '1210', 'name' => 'BCA', 'type' => 'asset', 'parent_id' => $this->acc($h->id, '1200'), 'is_cash' => true]);
        $this->assertTrue($acct->is_cash);
        $this->assertSame($this->acc($h->id, '1200'), $acct->parent_id);

        foreach ([
            'kode ganda' => ['code' => '1210', 'name' => 'X', 'type' => 'asset'],
            'kode tidak valid' => ['code' => 'a b!', 'name' => 'X', 'type' => 'asset'],
            'tipe induk beda' => ['code' => '9001', 'name' => 'X', 'type' => 'expense', 'parent_id' => $this->acc($h->id, '1000')],
            'kas bukan aset' => ['code' => '9002', 'name' => 'X', 'type' => 'expense', 'is_cash' => true],
            'tipe tidak valid' => ['code' => '9003', 'name' => 'X', 'type' => 'gaib'],
        ] as $label => $data) {
            try {
                $svc->create($h->id, $user->id, $data);
                $this->fail("{$label} seharusnya ditolak");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_induk_dari_rumah_tangga_lain_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [, $other] = $this->ownerWithHousehold('Lain');

        $this->expectException(DomainRuleViolation::class);
        app(AccountService::class)->create($h->id, $user->id, ['code' => '1211', 'name' => 'X', 'type' => 'asset', 'parent_id' => $this->acc($other->id, '1000')]);
    }

    public function test_ubah_metadata_menyimpan_revisi_dan_menaikkan_versi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(AccountService::class);
        $id = $this->acc($h->id, '5100');

        $updated = $svc->update($h->id, $id, $user->id, ['name' => 'Makanan & Minuman', 'description' => 'Belanja dapur']);

        $this->assertSame('Makanan & Minuman', $updated->name);
        $this->assertSame(2, $updated->version);
        $revision = AccountRevision::query()->where('account_id', $id)->firstOrFail();
        $this->assertSame(1, $revision->version);
        $this->assertSame('Makanan', $revision->snapshot['name']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'finance.account.updated', 'subject_id' => $id]);
    }

    public function test_akun_bawaan_atau_berjurnal_tidak_boleh_diubah_kode_tipe_atau_sifatnya(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(AccountService::class);

        try {
            $svc->update($h->id, $this->acc($h->id, '1510'), $user->id, ['type' => 'expense']);
            $this->fail('akun sistem seharusnya dikunci');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }

        $custom = $svc->create($h->id, $user->id, ['code' => '1220', 'name' => 'Bank X', 'type' => 'asset', 'is_cash' => true]);
        $svc->update($h->id, $custom->id, $user->id, ['code' => '1221']); // masih kosong: boleh
        $this->income($h->id, $user, $custom->id, '100');

        $this->expectException(DomainRuleViolation::class);
        $svc->update($h->id, $custom->id, $user->id, ['code' => '1222']);
    }

    public function test_pindah_induk_aman_tetapi_tidak_boleh_melingkar_atau_beda_tipe(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(AccountService::class);
        $parent = $svc->create($h->id, $user->id, ['code' => '1230', 'name' => 'Induk', 'type' => 'asset', 'is_postable' => false]);
        $child = $svc->create($h->id, $user->id, ['code' => '1231', 'name' => 'Anak', 'type' => 'asset', 'parent_id' => $parent->id]);

        $moved = $svc->update($h->id, $child->id, $user->id, ['parent_id' => $this->acc($h->id, '1000')]);
        $this->assertSame($this->acc($h->id, '1000'), $moved->parent_id);

        try {
            $svc->update($h->id, $parent->id, $user->id, ['parent_id' => $parent->id]);
            $this->fail('induk diri sendiri');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }
        $svc->update($h->id, $child->id, $user->id, ['parent_id' => $parent->id]);
        try {
            $svc->update($h->id, $parent->id, $user->id, ['parent_id' => $child->id]);
            $this->fail('siklus');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(DomainRuleViolation::class);
        $svc->update($h->id, $child->id, $user->id, ['parent_id' => $this->acc($h->id, '5000')]);
    }

    public function test_nonaktifkan_hanya_bila_saldo_nol_dan_akun_nonaktif_ditolak_posting(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(AccountService::class);
        $bank = $this->bank($h->id, $user);
        $this->income($h->id, $user, $bank, '100');

        try {
            $svc->setActive($h->id, $bank, $user->id, false);
            $this->fail('saldo tidak nol');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }

        $empty = $this->bank($h->id, $user, '1211', 'Bank Kosong');
        $svc->setActive($h->id, $empty, $user->id, false);
        $this->assertFalse(Account::query()->findOrFail($empty)->is_active);

        $this->expectException(DomainRuleViolation::class);
        $this->draftTx($h->id, $user, ['type' => 'income', 'amount' => '1', 'to_account_id' => $empty, 'category_account_id' => $this->acc($h->id, '4100')]);
    }

    public function test_hapus_hanya_akun_kosong_non_sistem(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(AccountService::class);
        $bank = $this->bank($h->id, $user);
        $this->income($h->id, $user, $bank, '100');

        foreach ([$bank, $this->acc($h->id, '1100')] as $protected) {
            try {
                $svc->delete($h->id, $protected, $user->id);
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }

        $free = $svc->create($h->id, $user->id, ['code' => '1299', 'name' => 'Sementara', 'type' => 'asset']);
        $svc->delete($h->id, $free->id, $user->id);
        $this->assertNull(Account::query()->find($free->id));
    }
}
