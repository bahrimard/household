<?php

declare(strict_types=1);

namespace Tests\Feature\Location;

use App\Modules\Planning\Contracts\Notifier;
use RuntimeException;

/** Notifier palsu untuk tes: merekam pemanggilan, dapat dipaksa melempar galat. */
final class FakeNotifier implements Notifier
{
    /** @var list<array{user: string, type: string, title: string, body: string, data: array<string, mixed>, household: ?string, url: ?string}> */
    public array $sent = [];

    public bool $failing = false;

    public function notify(string $userId, string $type, string $title, string $body, array $data = [], ?string $householdId = null, ?string $url = null): void
    {
        if ($this->failing) {
            throw new RuntimeException('notifikasi gagal');
        }
        $this->sent[] = ['user' => $userId, 'type' => $type, 'title' => $title, 'body' => $body, 'data' => $data, 'household' => $householdId, 'url' => $url];
    }

    /** @return list<string> user id penerima untuk tipe tertentu */
    public function recipientsOf(string $type): array
    {
        return array_values(array_map(fn (array $n) => $n['user'], array_filter($this->sent, fn (array $n) => $n['type'] === $type)));
    }
}
