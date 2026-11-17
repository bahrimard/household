<?php

declare(strict_types=1);

namespace App\Shared\Domain;

use InvalidArgumentException;
use JsonSerializable;

/** Nilai uang tidak berubah (immutable): jumlah desimal presisi tetap + kode ISO 4217. */
final class Money implements JsonSerializable
{
    private function __construct(
        public readonly string $amount,
        public readonly string $currency,
    ) {}

    public static function of(string|int $amount, string $currency): self
    {
        $currency = strtoupper($currency);
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException("Kode mata uang harus ISO 4217 (3 huruf): '{$currency}'");
        }

        return new self(Decimal::normalize($amount), $currency);
    }

    public static function zero(string $currency): self
    {
        return self::of('0', $currency);
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(Decimal::add($this->amount, $other->amount), $this->currency);
    }

    public function sub(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(Decimal::sub($this->amount, $other->amount), $this->currency);
    }

    public function negate(): self
    {
        return new self(Decimal::neg($this->amount), $this->currency);
    }

    public function multiply(string $factor): self
    {
        return new self(Decimal::mul($this->amount, $factor), $this->currency);
    }

    public function compare(self $other): int
    {
        $this->assertSameCurrency($other);

        return Decimal::cmp($this->amount, $other->amount);
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && Decimal::cmp($this->amount, $other->amount) === 0;
    }

    public function isZero(): bool
    {
        return Decimal::isZero($this->amount);
    }

    public function isPositive(): bool
    {
        return Decimal::cmp($this->amount, '0') > 0;
    }

    public function isNegative(): bool
    {
        return Decimal::cmp($this->amount, '0') < 0;
    }

    public function __toString(): string
    {
        return $this->amount.' '.$this->currency;
    }

    /** @return array{amount: string, currency: string} */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Mata uang berbeda: {$this->currency} vs {$other->currency}");
        }
    }
}
