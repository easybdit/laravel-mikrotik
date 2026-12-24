<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Exceptions\UnsafeOperationException;
use Illuminate\Support\Collection;

/** /system menus not covered by resource()/health()/systemIdentity(). */
final class SystemResource
{
    public function __construct(private readonly Transport $transport)
    {
    }

    /** @return array<string, mixed> e.g. ['time' => '10:00:00', 'date' => 'dec/24/2026', 'time-zone-name' => 'Asia/Dhaka'] */
    public function clock(): array
    {
        return $this->one('/system/clock');
    }

    /** @return array<string, mixed> e.g. ['model' => 'CCR1036-8G-2S+', 'serial-number' => '...', 'current-firmware' => '...'] */
    public function routerboard(): array
    {
        return $this->one('/system/routerboard');
    }

    /** @return Collection<int, array<string, mixed>> Installed packages and their versions. */
    public function packages(): Collection
    {
        return collect($this->rows('/system/package'));
    }

    /** RouterOS version string, e.g. "6.49.10" or "7.16.1", without the "(stable)" suffix. */
    public function version(): ?string
    {
        $version = $this->one('/system/resource')['version'] ?? null;

        return is_string($version) ? trim(explode(' ', $version)[0]) : null;
    }

    public function majorVersion(): ?int
    {
        $v = $this->version();

        return $v === null ? null : (int) explode('.', $v)[0];
    }

    /** Reboots the router. Every session on it drops, so confirm: true is required. */
    public function reboot(bool $confirm = false): void
    {
        if (!$confirm) {
            throw UnsafeOperationException::notConfirmed('reboot the router');
        }

        $this->transport->postWrite('/system/reboot');
    }

    private function one(string $path): array
    {
        $raw = $this->transport->get($path);

        return array_is_list($raw) ? (is_array($raw[0] ?? null) ? $raw[0] : []) : $raw;
    }

    private function rows(string $path): array
    {
        $raw = $this->transport->get($path);

        return array_is_list($raw) ? array_values(array_filter($raw, 'is_array')) : [$raw];
    }
}
