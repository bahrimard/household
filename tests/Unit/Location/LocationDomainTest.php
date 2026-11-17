<?php

declare(strict_types=1);

namespace Tests\Unit\Location;

use App\Modules\Location\Domain\ConsentRules;
use App\Modules\Location\Domain\Coordinates;
use App\Modules\Location\Domain\LocationScope;
use App\Modules\Location\Domain\RetentionPolicy;
use App\Modules\Location\Domain\ShareDuration;
use App\Modules\Location\Domain\SharePrecision;
use App\Shared\Domain\DomainRuleViolation;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocationDomainTest extends TestCase
{
    public function test_koordinat_valid_dan_pembulatan_perkiraan(): void
    {
        $c = Coordinates::of('-6.208812', 106.845634);
        $this->assertSame('-6.2088120', $c->latitudeString());
        $this->assertSame(-6.21, $c->approximate()->latitude);
        $this->assertSame(106.85, $c->approximate()->longitude);
        $this->assertStringContainsString('openstreetmap.org', $c->openStreetMapUrl());
    }

    /** @return array<string, array{mixed, mixed}> */
    public static function invalidCoordinates(): array
    {
        return [
            'lat terlalu besar' => [90.1, 0], 'lat terlalu kecil' => [-91, 0], 'lng terlalu besar' => [0, 180.5],
            'bukan angka' => ['abc', 1], 'null' => [null, null], 'nan' => [NAN, 1], 'tak hingga' => [1, INF],
        ];
    }

    #[DataProvider('invalidCoordinates')]
    public function test_koordinat_tidak_valid_ditolak(mixed $lat, mixed $lng): void
    {
        $this->expectException(DomainRuleViolation::class);
        Coordinates::of($lat, $lng);
    }

    public function test_batas_koordinat_diterima(): void
    {
        $this->assertSame(90.0, Coordinates::of(90, 180)->latitude);
        $this->assertSame(-180.0, Coordinates::of(-90, -180)->longitude);
    }

    public function test_izin_aktif_hanya_bila_tidak_dicabut_dan_belum_kedaluwarsa(): void
    {
        $now = new DateTimeImmutable('2026-06-01 12:00:00');
        $this->assertTrue(ConsentRules::isActive(null, null, $now));
        $this->assertTrue(ConsentRules::isActive(null, $now->modify('+1 minute'), $now));
        $this->assertFalse(ConsentRules::isActive(null, $now, $now));
        $this->assertFalse(ConsentRules::isActive(null, $now->modify('-1 second'), $now));
        $this->assertFalse(ConsentRules::isActive($now->modify('-1 hour'), null, $now));
    }

    public function test_aturan_persetujuan_eksplisit_dan_penerima_berbeda(): void
    {
        ConsentRules::assertExplicitConsent(true);
        ConsentRules::assertDistinctPeople('a', 'b');

        $this->expectException(DomainRuleViolation::class);
        ConsentRules::assertExplicitConsent(false);
    }

    public function test_batas_waktu_persetujuan(): void
    {
        $now = new DateTimeImmutable('2026-06-01');
        ConsentRules::assertExpiry(null, $now);
        ConsentRules::assertExpiry($now->modify('+30 days'), $now);

        foreach ([$now->modify('-1 day'), $now, $now->modify('+400 days')] as $bad) {
            try {
                ConsentRules::assertExpiry($bad, $now);
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_parse_cakupan_menghilangkan_duplikat_dan_menolak_yang_asing(): void
    {
        $this->assertSame([LocationScope::Live, LocationScope::History], ConsentRules::parseScopes(['live', 'history', 'live']));

        $this->expectException(DomainRuleViolation::class);
        ConsentRules::parseScopes(['live', 'admin']);
    }

    public function test_cakupan_punya_tipe_resource_terpisah(): void
    {
        $types = array_map(fn (LocationScope $s) => $s->resourceType(), LocationScope::cases());
        $this->assertSame(['location.live', 'location.history', 'location.emergency'], $types);
        $this->assertSame(['live', 'history', 'emergency'], LocationScope::values());
    }

    public function test_durasi_persetujuan_dan_berbagi(): void
    {
        $this->assertNull(ConsentRules::parseDurationDays('continuous'));
        $this->assertSame(7, ConsentRules::parseDurationDays('7'));
        $this->assertNull(ShareDuration::parse('continuous'));
        $this->assertSame(60, ShareDuration::parse('60'));
        $this->assertArrayHasKey('continuous', ShareDuration::options());

        foreach ([fn () => ConsentRules::parseDurationDays('8'), fn () => ShareDuration::parse('7'), fn () => ShareDuration::parse('')] as $bad) {
            try {
                $bad();
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_retensi_batas_dan_cutoff(): void
    {
        $this->assertSame(1, RetentionPolicy::validate('1'));
        $this->assertSame(365, RetentionPolicy::validate(365));
        $cutoff = RetentionPolicy::cutoff(new DateTimeImmutable('2026-03-31'), 30);
        $this->assertSame('2026-03-01', $cutoff->format('Y-m-d'));

        foreach ([0, 366, 'x', 1.5] as $bad) {
            try {
                RetentionPolicy::validate($bad);
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_presisi_exact_tidak_mengubah_koordinat(): void
    {
        $c = Coordinates::of(-6.208812, 106.845634);
        $this->assertSame($c, SharePrecision::Exact->apply($c));
        $this->assertSame(-6.21, SharePrecision::parse('approx')->apply($c)->latitude);
    }
}
