<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;

/** /ip/hotspot and its sub-menus. */
final class HotspotResource
{
    public function __construct(private readonly Transport $transport)
    {
    }

    public function servers(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/hotspot', 'hotspot server', ['name', 'interface']);
    }

    public function serverProfiles(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/hotspot/profile', 'hotspot server profile', ['name'], toggle: false);
    }

    public function users(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/hotspot/user', 'hotspot user', ['name']);
    }

    public function userProfiles(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/hotspot/user/profile', 'hotspot user profile', ['name'], toggle: false);
    }

    public function active(): HotspotActiveResource
    {
        return new HotspotActiveResource($this->transport);
    }

    public function hosts(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/hotspot/host', 'hotspot host', toggle: false);
    }

    public function ipBindings(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/hotspot/ip-binding', 'hotspot IP binding');
    }

    public function cookies(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/hotspot/cookie', 'hotspot cookie', toggle: false);
    }

    public function walledGarden(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/hotspot/walled-garden', 'walled-garden entry');
    }

    public function walledGardenIp(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ip/hotspot/walled-garden/ip', 'walled-garden IP entry');
    }
}
