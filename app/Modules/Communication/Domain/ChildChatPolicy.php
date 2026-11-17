<?php

declare(strict_types=1);

namespace App\Modules\Communication\Domain;

/**
 * Kebijakan obrolan untuk anak (PRD §2.1 D, §5.6), ditetapkan wali dan ditegakkan di server.
 *  - allowed: anak boleh di percakapan mana pun yang ia ikuti.
 *  - restricted: hanya percakapan yang melibatkan wali (default, privacy by design).
 *  - disabled: tidak boleh memakai obrolan sama sekali.
 */
enum ChildChatPolicy: string
{
    case Allowed = 'allowed';
    case Restricted = 'restricted';
    case Disabled = 'disabled';

    public static function default(): self
    {
        return self::Restricted;
    }

    public function permits(bool $involvesGuardian): bool
    {
        return match ($this) {
            self::Allowed => true,
            self::Restricted => $involvesGuardian,
            self::Disabled => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Allowed => 'Diizinkan',
            self::Restricted => 'Terbatas (hanya bersama wali)',
            self::Disabled => 'Dinonaktifkan',
        };
    }
}
