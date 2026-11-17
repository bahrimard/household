<?php

declare(strict_types=1);

namespace Tests\Unit\Accounting;

use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Domain\AccountRef;
use App\Modules\Accounting\Domain\AccountType;
use App\Modules\Accounting\Domain\Amount;
use App\Modules\Accounting\Domain\JournalValidator;
use App\Shared\Domain\DomainRuleViolation;
use PHPUnit\Framework\TestCase;

final class JournalValidatorTest extends TestCase
{
    public function test_jurnal_seimbang_lolos_dan_total_dihitung_presisi_tetap(): void
    {
        $lines = JournalValidator::normalize([
            new JournalLineData('a', '0.1'), new JournalLineData('b', '0.2'),
            new JournalLineData('c', '0', '0.3'),
        ]);
        JournalValidator::assertBalanced($lines);

        $this->assertSame(['0.3000', '0.3000'], JournalValidator::totals($lines));
    }

    public function test_jurnal_tidak_seimbang_ditolak(): void
    {
        $lines = JournalValidator::normalize([new JournalLineData('a', '100'), new JournalLineData('b', '0', '99.9999')]);

        $this->expectException(DomainRuleViolation::class);
        $this->expectExceptionMessage('tidak seimbang');
        JournalValidator::assertBalanced($lines);
    }

    public function test_baris_harus_tepat_satu_sisi_positif_dan_minimal_dua_baris(): void
    {
        foreach ([
            [new JournalLineData('a', '10', '10'), new JournalLineData('b', '0', '0')],
            [new JournalLineData('a', '0', '0'), new JournalLineData('b', '0', '0')],
            [new JournalLineData('a', '10')],
            [],
        ] as $lines) {
            try {
                JournalValidator::normalize($lines);
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_jumlah_negatif_atau_lebih_dari_empat_desimal_ditolak(): void
    {
        foreach (['-1', '1.12345', 'abc', '', '1e5', '12345678901234567'] as $bad) {
            try {
                Amount::parse($bad);
                $this->fail("'{$bad}' seharusnya ditolak");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('1500.5000', Amount::parse('1500.5'));
        $this->assertSame('1500.5000', Amount::parse(1500.5));
        $this->assertSame('7.0000', Amount::parse(7));
    }

    public function test_validasi_akun_postable_aktif_mata_uang_dan_kepemilikan(): void
    {
        $mk = fn (string $id, bool $postable = true, bool $active = true, string $cur = 'IDR', string $h = 'h1') => new AccountRef($id, $h, $id, $id, AccountType::Asset, false, false, $postable, $active, $cur);
        $lines = [new JournalLineData('a', '1'), new JournalLineData('b', '0', '1')];

        JournalValidator::assertAccounts('h1', 'IDR', $lines, ['a' => $mk('a'), 'b' => $mk('b')]);

        foreach ([
            'grup' => ['a' => $mk('a', postable: false), 'b' => $mk('b')],
            'nonaktif' => ['a' => $mk('a'), 'b' => $mk('b', active: false)],
            'mata uang' => ['a' => $mk('a'), 'b' => $mk('b', cur: 'USD')],
            'rumah tangga lain' => ['a' => $mk('a', h: 'h2'), 'b' => $mk('b')],
            'tidak ada' => ['a' => $mk('a')],
        ] as $label => $accounts) {
            try {
                JournalValidator::assertAccounts('h1', 'IDR', $lines, $accounts);
                $this->fail("{$label} seharusnya ditolak");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_tanda_saldo_per_kelompok(): void
    {
        $this->assertSame('70.0000', AccountType::Asset->signedBalance('100', '30'));
        $this->assertSame('-70.0000', AccountType::Liability->signedBalance('100', '30'));
        $this->assertSame('70.0000', AccountType::Income->signedBalance('30', '100'));
        $this->assertSame('70.0000', AccountType::Expense->signedBalance('100', '30'));
    }
}
