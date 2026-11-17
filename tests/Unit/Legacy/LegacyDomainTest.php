<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use App\Modules\Legacy\Domain\AllowedFileTypes;
use App\Modules\Legacy\Domain\BeneficiaryRules;
use App\Modules\Legacy\Domain\EmergencyAccessRules as Rules;
use App\Shared\Domain\DomainRuleViolation;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacyDomainTest extends TestCase
{
    private function at(string $when): DateTimeImmutable
    {
        return new DateTimeImmutable($when);
    }

    public function test_masa_tunggu_dan_kedaluwarsa_akses_dihitung_dari_hari(): void
    {
        $this->assertEquals($this->at('2026-03-08 10:00'), Rules::waitUntil($this->at('2026-03-01 10:00'), 7));
        $this->assertEquals($this->at('2026-04-07 10:00'), Rules::accessExpiry($this->at('2026-03-08 10:00'), 30));
    }

    public function test_persetujuan_otomatis_hanya_untuk_pending_kebijakan_otomatis_dan_masa_tunggu_lewat(): void
    {
        $wait = $this->at('2026-03-08 10:00');
        $this->assertFalse(Rules::isDueForAutoApproval('pending', Rules::POLICY_AUTO, $wait, $this->at('2026-03-08 09:59')));
        $this->assertTrue(Rules::isDueForAutoApproval('pending', Rules::POLICY_AUTO, $wait, $this->at('2026-03-08 10:00')));
        $this->assertFalse(Rules::isDueForAutoApproval('pending', Rules::POLICY_MANUAL, $wait, $this->at('2026-04-01 00:00')));
        foreach (['approved', 'denied', 'cancelled', 'expired'] as $status) {
            $this->assertFalse(Rules::isDueForAutoApproval($status, Rules::POLICY_AUTO, $wait, $this->at('2026-04-01 00:00')), $status);
        }
    }

    public function test_permintaan_manual_basi_setelah_ttl(): void
    {
        $wait = $this->at('2026-03-08 10:00');
        $this->assertFalse(Rules::isManualRequestStale('pending', Rules::POLICY_MANUAL, $wait, $this->at('2026-04-06 10:00')));
        $this->assertTrue(Rules::isManualRequestStale('pending', Rules::POLICY_MANUAL, $wait, $this->at('2026-04-07 10:00')));
        $this->assertFalse(Rules::isManualRequestStale('pending', Rules::POLICY_AUTO, $wait, $this->at('2026-12-01 00:00')));
    }

    public function test_akses_kedaluwarsa_hanya_untuk_status_approved(): void
    {
        $exp = $this->at('2026-04-07 10:00');
        $this->assertTrue(Rules::isAccessExpired('approved', $exp, $this->at('2026-04-07 10:00')));
        $this->assertFalse(Rules::isAccessExpired('approved', $exp, $this->at('2026-04-07 09:59')));
        $this->assertFalse(Rules::isAccessExpired('denied', $exp, $this->at('2027-01-01 00:00')));
        $this->assertFalse(Rules::isAccessExpired('approved', null, $this->at('2027-01-01 00:00')));
    }

    public function test_hanya_pending_yang_dapat_diputuskan(): void
    {
        Rules::assertPending('pending');
        $this->addToAssertionCount(1);

        $this->expectException(DomainRuleViolation::class);
        Rules::assertPending('approved');
    }

    /** @return iterable<string, array{string, string, int, int, string}> */
    public static function pengaturanTidakValid(): iterable
    {
        yield 'peran' => ['raja', 'auto_after_wait', 7, 30, 'all'];
        yield 'kebijakan' => ['executor', 'langsung', 7, 30, 'all'];
        yield 'masa tunggu nol' => ['executor', 'auto_after_wait', 0, 30, 'all'];
        yield 'masa tunggu 91' => ['executor', 'auto_after_wait', 91, 30, 'all'];
        yield 'akses nol' => ['executor', 'auto_after_wait', 7, 0, 'all'];
        yield 'akses 366' => ['executor', 'auto_after_wait', 7, 366, 'all'];
        yield 'cakupan' => ['executor', 'auto_after_wait', 7, 30, 'semua'];
    }

    #[DataProvider('pengaturanTidakValid')]
    public function test_pengaturan_kontak_tidak_valid_ditolak(string $role, string $policy, int $wait, int $access, string $scope): void
    {
        $this->expectException(DomainRuleViolation::class);
        Rules::assertContactSettings($role, $policy, $wait, $access, $scope);
    }

    public function test_pengaturan_kontak_valid_diterima(): void
    {
        Rules::assertContactSettings('trustee', Rules::POLICY_MANUAL, 1, 365, 'wills');
        $this->addToAssertionCount(1);
    }

    public function test_cakupan_permintaan_mengikuti_dan_tidak_melebihi_penunjukan(): void
    {
        $this->assertSame('documents', Rules::resolveScope('documents', null));
        $this->assertSame('wills', Rules::resolveScope('all', 'wills'));
        $this->assertSame('all', Rules::resolveScope('all', ''));

        $this->expectException(DomainRuleViolation::class);
        Rules::resolveScope('documents', 'all');
    }

    /** @return iterable<string, array{string, string}> */
    public static function berkasDiizinkan(): iterable
    {
        yield 'pdf' => ['application/pdf', 'pdf'];
        yield 'jpeg' => ['image/jpeg', 'jpeg'];
        yield 'jpg huruf besar' => ['image/jpeg', 'JPG'];
        yield 'png' => ['image/png', 'png'];
        yield 'webp' => ['image/webp', 'webp'];
        yield 'txt' => ['text/plain', 'txt'];
        yield 'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'];
    }

    #[DataProvider('berkasDiizinkan')]
    public function test_tipe_berkas_yang_diizinkan(string $mime, string $ext): void
    {
        AllowedFileTypes::assertAllowed($mime, $ext, 1024);
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function berkasDitolak(): iterable
    {
        yield 'html' => ['text/html', 'pdf', 100];
        yield 'php' => ['text/x-php', 'png', 100];
        yield 'exe' => ['application/x-dosexec', 'exe', 100];
        yield 'svg' => ['image/svg+xml', 'svg', 100];
        yield 'ekstensi tidak cocok' => ['application/pdf', 'jpg', 100];
        yield 'kosong' => ['application/pdf', 'pdf', 0];
        yield 'lebih dari 20 MB' => ['application/pdf', 'pdf', AllowedFileTypes::MAX_BYTES + 1];
    }

    #[DataProvider('berkasDitolak')]
    public function test_tipe_berkas_yang_ditolak(string $mime, string $ext, int $size): void
    {
        $this->expectException(DomainRuleViolation::class);
        AllowedFileTypes::assertAllowed($mime, $ext, $size);
    }

    public function test_batas_tepat_20_mb_diterima(): void
    {
        AllowedFileTypes::assertAllowed('application/pdf', 'pdf', AllowedFileTypes::MAX_BYTES);
        $this->addToAssertionCount(1);
    }

    public function test_total_persentase_penerima_manfaat(): void
    {
        BeneficiaryRules::assertTotal(['50', '25.5', null, '24.5']);
        BeneficiaryRules::assertTotal([]);
        BeneficiaryRules::assertTotal(['100']);
        $this->addToAssertionCount(3);

        $this->expectException(DomainRuleViolation::class);
        BeneficiaryRules::assertTotal(['60', '40.0001']);
    }

    public function test_persentase_negatif_atau_bukan_angka_ditolak(): void
    {
        foreach ([['-1'], ['101'], ['abc']] as $bad) {
            try {
                BeneficiaryRules::assertTotal($bad);
                $this->fail('seharusnya ditolak: '.$bad[0]);
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
