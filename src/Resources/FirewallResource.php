<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Support\ResponseNormalizer;

/**
 * Namespace object for RouterOS's `/ip/firewall/*` menus (P15).
 * Implements filter() only (`/ip/firewall/filter`) — a deliberately
 * small first slice, the same "one menu at a time" approach P13 took
 * for `/ip/*` (NAT, mangle, address-list, etc. are not implemented).
 */
final class FirewallResource
{
    public function __construct(
        private readonly Transport $transport,
        private readonly ResponseNormalizer $normalizer,
    ) {
    }

    public function filter(): FirewallFilterResource
    {
        return new FirewallFilterResource($this->transport, $this->normalizer);
    }

    public function addressLists(): AddressListResource
    {
        return new AddressListResource($this->transport);
    }

    public function nat(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/firewall/nat', 'NAT rule', ['chain']);
    }

    public function mangle(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/firewall/mangle', 'mangle rule', ['chain']);
    }

    public function raw(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/firewall/raw', 'raw rule', ['chain']);
    }

    /** Connection tracking table; read-only here. */
    public function connections(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/firewall/connection', 'tracked connection', toggle: false, writable: false);
    }
}
