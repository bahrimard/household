<?php

declare(strict_types=1);

namespace App\Shared\Support;

/** Daftar menu navigasi utama (PRD §18.1). Tiap modul mendaftarkan itemnya sendiri. */
final class NavRegistry
{
    /** @var array<string, array{label: string, route: string, order: int, permission: ?string, match: string}> */
    private array $items = [];

    public function add(string $key, string $label, string $route, int $order, ?string $permission = null, ?string $match = null): void
    {
        $this->items[$key] = [
            'label' => $label,
            'route' => $route,
            'order' => $order,
            'permission' => $permission,
            'match' => $match ?? $route,
        ];
    }

    /** @return array<string, array{label: string, route: string, order: int, permission: ?string, match: string}> */
    public function all(): array
    {
        $items = $this->items;
        uasort($items, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        return $items;
    }
}
