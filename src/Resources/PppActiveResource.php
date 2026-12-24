<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Illuminate\Support\Collection;

/**
 * Online PPP sessions (/ppp/active): who is connected, and kicking a
 * session (the user can dial again; their secret is not touched).
 */
final class PppActiveResource
{
    private RecordMenu $menu;

    public function __construct(Transport $transport)
    {
        $this->menu = new RecordMenu($transport, '/ppp/active', 'PPP active session', toggle: false);
    }

    /**
     * @param array<string, scalar> $filter e.g. ['service' => 'pppoe']
     * @return Collection<int, array<string, mixed>>
     */
    public function list(array $filter = []): Collection
    {
        return $this->menu->list($filter);
    }

    public function find(string $username): ?array
    {
        return $this->menu->first(['name' => $username]);
    }

    public function isOnline(string $username): bool
    {
        return $this->find($username) !== null;
    }

    public function count(): int
    {
        return $this->list()->count();
    }

    /** Disconnects every session of $username. Returns how many were cut. */
    public function kick(string $username): int
    {
        return $this->menu->removeWhere(['name' => $username]);
    }

    public function kickId(string $id): void
    {
        $this->menu->remove($id);
    }
}
