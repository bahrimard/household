<?php

declare(strict_types=1);

namespace Tests\Unit\Communication;

use App\Modules\Communication\Domain\ChildChatPolicy;
use App\Modules\Communication\Domain\NoteRules;
use App\Shared\Domain\DomainRuleViolation;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CommunicationDomainTest extends TestCase
{
    public function test_kebijakan_anak_default_adalah_terbatas(): void
    {
        $this->assertSame(ChildChatPolicy::Restricted, ChildChatPolicy::default());
    }

    public function test_matriks_kebijakan_anak(): void
    {
        $this->assertTrue(ChildChatPolicy::Allowed->permits(false));
        $this->assertTrue(ChildChatPolicy::Allowed->permits(true));
        $this->assertFalse(ChildChatPolicy::Restricted->permits(false));
        $this->assertTrue(ChildChatPolicy::Restricted->permits(true));
        $this->assertFalse(ChildChatPolicy::Disabled->permits(true));
        $this->assertFalse(ChildChatPolicy::Disabled->permits(false));
    }

    public function test_kedaluwarsa_berbagi_harus_dalam_rentang(): void
    {
        $now = new DateTimeImmutable('2026-01-01 00:00:00');
        NoteRules::assertShareExpiry($now, $now->modify('+1 day'));
        NoteRules::assertShareExpiry($now, $now->modify('+90 days'));
        $this->addToAssertionCount(2);

        $this->expectException(DomainRuleViolation::class);
        NoteRules::assertShareExpiry($now, $now->modify('+5 minutes'));
    }

    public function test_kedaluwarsa_berbagi_terlalu_lama_ditolak(): void
    {
        $now = new DateTimeImmutable('2026-01-01 00:00:00');
        $this->expectException(DomainRuleViolation::class);
        NoteRules::assertShareExpiry($now, $now->modify('+91 days'));
    }

    public function test_passcode_minimal_enam_karakter(): void
    {
        NoteRules::assertPasscode('abcdef');
        $this->addToAssertionCount(1);

        $this->expectException(DomainRuleViolation::class);
        NoteRules::assertPasscode('abc12');
    }
}
