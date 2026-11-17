<?php

declare(strict_types=1);

namespace Tests\Feature\Communication\Fakes;

use App\Modules\Planning\Contracts\Notifier;

/** Notifier palsu: menyimpan pemanggilan agar dapat diperiksa tes. */
final class FakeNotifier implements Notifier
{
    /** @var list<array{user: string, type: string, title: string, body: string, data: array<string, mixed>}> */
    public array $sent = [];

    public function notify(string $userId, string $type, string $title, string $body, array $data = [], ?string $householdId = null, ?string $url = null): void
    {
        $this->sent[] = ['user' => $userId, 'type' => $type, 'title' => $title, 'body' => $body, 'data' => $data];
    }

    /** @return list<array{user: string, type: string, title: string, body: string, data: array<string, mixed>}> */
    public function ofType(string $type): array
    {
        return array_values(array_filter($this->sent, fn (array $n) => $n['type'] === $type));
    }
}
