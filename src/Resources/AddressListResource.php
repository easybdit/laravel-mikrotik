<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Illuminate\Support\Collection;

/**
 * Firewall address lists (/ip/firewall/address-list), e.g. the
 * "expired" or "blocked" lists an ISP uses to redirect unpaid users.
 */
final class AddressListResource
{
    private RecordMenu $menu;

    public function __construct(Transport $transport)
    {
        $this->menu = new RecordMenu($transport, '/ip/firewall/address-list', 'address-list entry', ['list', 'address']);
    }

    /** The plain menu, for anything not covered below. */
    public function menu(): RecordMenu
    {
        return $this->menu;
    }

    /** @return Collection<int, array<string, mixed>> */
    public function entries(?string $list = null): Collection
    {
        return $this->menu->list($list === null ? [] : ['list' => $list]);
    }

    public function contains(string $list, string $address): bool
    {
        return $this->menu->exists(['list' => $list, 'address' => $address]);
    }

    /**
     * Adds $address to $list unless it is already there.
     * $timeout uses RouterOS syntax, e.g. "1d", "02:00:00".
     */
    public function add(string $list, string $address, ?string $comment = null, ?string $timeout = null): array
    {
        $existing = $this->menu->first(['list' => $list, 'address' => $address]);
        if ($existing !== null) {
            return $existing;
        }

        return $this->menu->add(array_filter(
            ['list' => $list, 'address' => $address, 'comment' => $comment, 'timeout' => $timeout],
            fn ($v) => $v !== null,
        ));
    }

    /** Removes $address from $list. Returns how many entries were removed. */
    public function removeAddress(string $list, string $address): int
    {
        return $this->menu->removeWhere(['list' => $list, 'address' => $address]);
    }
}
