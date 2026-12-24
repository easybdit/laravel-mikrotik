<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Support\ResponseNormalizer;

/**
 * Namespace object for RouterOS's `/ip/*` menus. P13 implemented
 * addresses() (`/ip/address`); P19/P20 add pools() (`/ip/pool`) and
 * routes() (`/ip/route`). Still a deliberately small slice, not the
 * whole `/ip` tree.
 */
final class IpResource
{
    public function __construct(
        private readonly Transport $transport,
        private readonly ResponseNormalizer $normalizer,
    ) {
    }

    public function addresses(): IpAddressResource
    {
        return new IpAddressResource($this->transport, $this->normalizer);
    }

    public function pools(): IpPoolResource
    {
        return new IpPoolResource($this->transport, $this->normalizer);
    }

    public function routes(): IpRouteResource
    {
        return new IpRouteResource($this->transport, $this->normalizer);
    }

    public function arp(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/arp', 'ARP entry', ['address', 'interface']);
    }

    /** Neighbours seen by MNDP/CDP/LLDP; read-only. */
    public function neighbors(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/neighbor', 'IP neighbor', toggle: false, writable: false);
    }

    /** Router services (api, api-ssl, www-ssl, winbox, ssh, ...). */
    public function services(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/service', 'IP service');
    }

    public function dhcpClients(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/dhcp-client', 'DHCP client', ['interface']);
    }
}
