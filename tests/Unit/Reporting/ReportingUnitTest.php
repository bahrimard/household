<?php

declare(strict_types=1);

namespace Tests\Unit\Reporting;

use App\Modules\Reporting\Application\SavedReportService;
use App\Modules\Reporting\Data\ExternalEvent;
use App\Modules\Reporting\Infrastructure\Google\GoogleApiException;
use App\Modules\Reporting\Infrastructure\Google\GoogleCredentials;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class ReportingUnitTest extends TestCase
{
    public function test_parse_parameters_mengabaikan_baris_kosong_dan_merapikan_spasi(): void
    {
        $params = SavedReportService::parseParameters("  periode = 2026-11 \n\n format=ringkas=ya \r\n");

        $this->assertSame(['periode' => '2026-11', 'format' => 'ringkas=ya'], $params);
    }

    public function test_parse_parameters_kosong_menghasilkan_array_kosong(): void
    {
        $this->assertSame([], SavedReportService::parseParameters(null));
        $this->assertSame([], SavedReportService::parseParameters("\n \n"));
    }

    public function test_parse_parameters_menolak_kunci_berbahaya(): void
    {
        foreach (['a b=1', 'x;drop=1', '../etc=1', '<script>=1'] as $line) {
            try {
                SavedReportService::parseParameters($line);
                $this->fail("'{$line}' seharusnya ditolak");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_scope_integrasi_mencakup_calendar_dan_youtube(): void
    {
        $scopes = GoogleCredentials::scopes();

        $this->assertContains('https://www.googleapis.com/auth/calendar.events', $scopes);
        $this->assertContains('https://www.googleapis.com/auth/youtube.upload', $scopes);
        $this->assertContains('https://www.googleapis.com/auth/youtube', $scopes);
    }

    public function test_galat_google_membawa_status_dan_penanda_hubungkan_ulang(): void
    {
        $e = new GoogleApiException('x', 401, true);

        $this->assertSame(401, $e->status);
        $this->assertSame(401, $e->getCode());
        $this->assertTrue($e->reconnectRequired);
        $this->assertInstanceOf(\RuntimeException::class, $e); // kontrak: pemanggil menangani RuntimeException
    }

    public function test_external_event_immutable_dengan_nilai_bawaan(): void
    {
        $event = new ExternalEvent(null, 'Judul', CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-02'));

        $this->assertNull($event->externalId);
        $this->assertFalse($event->allDay);
        $this->assertNull($event->location);
    }
}
