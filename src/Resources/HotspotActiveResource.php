<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Illuminate\Support\Collection;

/** Logged-in hotspot users (/ip/hotspot/active). */
final class HotspotActiveResource
{
    private RecordMenu $menu;

    public function __construct(Transport $transport)
    {
        $this->menu = new RecordMenu($transport, '/ip/hotspot/active', 'hotspot active session', toggle: false);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function list(array $filter = []): Collection
    {
        return $this->menu->list($filter);
    }

    public function find(string $user): ?array
    {
        return $this->menu->first(['user' => $user]);
    }

    /** Logs $user out of the hotspot. Returns how many sessions ended. */
    public function kick(string $user): int
    {
        return $this->menu->removeWhere(['user' => $user]);
    }
}
