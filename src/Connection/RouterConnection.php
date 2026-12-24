<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Connection;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\DTO\HealthReading;
use Easybdit\LaravelMikrotik\DTO\InterfaceCollection;
use Easybdit\LaravelMikrotik\DTO\InterfaceRate;
use Easybdit\LaravelMikrotik\DTO\LogCollection;
use Easybdit\LaravelMikrotik\DTO\RouterResource;
use Easybdit\LaravelMikrotik\Resources\DhcpResource;
use Easybdit\LaravelMikrotik\Resources\HotspotResource;
use Easybdit\LaravelMikrotik\Resources\RadiusResource;
use Easybdit\LaravelMikrotik\Resources\RecordMenu;
use Easybdit\LaravelMikrotik\Resources\SystemResource;
use Easybdit\LaravelMikrotik\Resources\ToolsResource;
use Easybdit\LaravelMikrotik\Resources\DnsResource;
use Easybdit\LaravelMikrotik\Resources\FirewallResource;
use Easybdit\LaravelMikrotik\Resources\InterfaceResource;
use Easybdit\LaravelMikrotik\Resources\IpResource;
use Easybdit\LaravelMikrotik\Resources\PppResource;
use Easybdit\LaravelMikrotik\Resources\QueueResource;
use Easybdit\LaravelMikrotik\Resources\SchedulerResource;
use Easybdit\LaravelMikrotik\Resources\SystemIdentityResource;
use Easybdit\LaravelMikrotik\Resources\UserResource;
use Easybdit\LaravelMikrotik\Support\ResponseNormalizer;

/**
 * One configured, named MikroTik router. This is the object returned by
 * Mikrotik::connection('name') and is the package's main public API
 * surface — consumers never touch a Transport or ResponseNormalizer
 * directly.
 */
final class RouterConnection
{
    public function __construct(
        private readonly string $name,
        private readonly Transport $transport,
        private readonly ResponseNormalizer $normalizer,
        private readonly ?string $username = null,
    ) {
    }

    /** The connection name this instance was resolved for (e.g. "office-main"). */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Router identity/resource info (RouterOS `/system/resource`).
     */
    public function resource(): RouterResource
    {
        return $this->normalizer->normalizeResource($this->transport->get('/system/resource'));
    }

    /**
     * Hardware health sensors (RouterOS `/system/health`). The returned
     * set of sensors varies by device — see HealthReading/HealthSensor.
     */
    public function health(): HealthReading
    {
        return $this->normalizer->normalizeHealth($this->transport->get('/system/health'));
    }

    /**
     * Concurrently fetches resource()+health()+interfaces() in one
     * round trip (P24) instead of three sequential ones — measured
     * directly against a real device (RouterOS 7.10.2, RB3011UiAS):
     * ~1000-1250ms sequential vs. ~650-700ms concurrent (bounded by
     * interfaces(), the slowest of the three) — roughly halving total
     * latency. Returns the exact same typed DTOs resource()/health()/
     * interfaces() already return; behavior/normalization is
     * unchanged, only how the underlying HTTP requests are issued.
     * Used internally by Monitoring\SnapshotRecorder, which previously
     * called all three sequentially.
     *
     * @return array{resource: RouterResource, health: HealthReading, interfaces: InterfaceCollection}
     */
    public function pollAll(): array
    {
        $raw = $this->transport->getMany([
            'resource'   => ['path' => '/system/resource'],
            'health'     => ['path' => '/system/health'],
            'interfaces' => ['path' => '/interface'],
        ]);

        return [
            'resource'   => $this->normalizer->normalizeResource($raw['resource']),
            'health'     => $this->normalizer->normalizeHealth($raw['health']),
            'interfaces' => $this->normalizer->normalizeInterfaces($raw['interfaces']),
        ];
    }

    /**
     * Router interfaces (RouterOS `/interface`), including cumulative
     * traffic counters (bytes/packets since the interface last reset —
     * typically the last reboot). This is NOT a live/instantaneous
     * throughput reading — see interfaceRate() for a one-shot rate
     * reading, or poll this method twice and divide the counter delta
     * by the elapsed interval to compute your own throughput.
     */
    public function interfaces(): InterfaceCollection
    {
        return $this->normalizer->normalizeInterfaces($this->transport->get('/interface'));
    }

    /**
     * A one-shot traffic-rate snapshot for a single interface (RouterOS
     * `/interface monitor-traffic ... once`). Unlike interfaces()'s
     * cumulative counters, these are instantaneous rates RouterOS itself
     * computes over a brief internal sampling window at the moment of
     * the call — still not a live/streaming reading (RouterOS's REST API
     * has no supported way to keep a "monitor" command running; each
     * call here is a fresh, independent request).
     *
     * @throws \Easybdit\LaravelMikrotik\Exceptions\RouterOsException If $interfaceName does not exist on the router.
     */
    public function interfaceRate(string $interfaceName): InterfaceRate
    {
        return $this->normalizer->normalizeInterfaceRate(
            $this->transport->post('/interface/monitor-traffic', ['interface' => $interfaceName, 'once' => ''])
        );
    }

    /**
     * Router log entries (RouterOS `/log`), most-recent-first-or-last
     * exactly as RouterOS returns them (this package does not reorder
     * them). $filter is sent as simple equality query parameters (e.g.
     * ['topics' => 'critical']) — RouterOS REST's documented GET
     * query-string filtering form. This does not support RouterOS's
     * `~` (contains/regex) console filter operator.
     *
     * @param array<string, scalar> $filter
     */
    public function logs(array $filter = []): LogCollection
    {
        return $this->normalizer->normalizeLogs($this->transport->get('/log', $filter));
    }

    /**
     * Generic, read-only access to any RouterOS REST menu this package
     * does not (or does not yet) expose a named/typed method for, e.g.
     * `$router->menu('ip/address')->get()`. See Menu's own docblock for
     * exactly what it does and does not do — in short: GET-only, no
     * write operations, raw untyped rows, no change to any other method
     * on this class.
     *
     * @throws \Easybdit\LaravelMikrotik\Exceptions\InvalidMenuPathException $path is not a plain, safe RouterOS menu path.
     */
    public function menu(string $path): Menu
    {
        return new Menu($this->transport, $path);
    }

    /**
     * Typed, read+write access to RouterOS's `/ip/*` menus (P13 —
     * currently `ip()->addresses()` only, mapping to `/ip/address`; see
     * Resources\IpResource). Uses P12's write transport
     * (put()/patch()/delete()) directly — this is unrelated to menu()
     * above, which remains GET-only.
     */
    public function ip(): IpResource
    {
        return new IpResource($this->transport, $this->normalizer);
    }

    /**
     * Typed, read+write access to RouterOS's `/interface` menu (P14):
     * list()/find()/update()/enable()/disable(). Deliberately named
     * singular ("interface", not "interfaces") to avoid any confusion
     * with interfaces() above, which is unrelated, unchanged, and
     * remains read-only — this uses P12's write transport directly, the
     * same relationship ip() has with menu().
     */
    public function interface(): InterfaceResource
    {
        return new InterfaceResource($this->transport, $this->normalizer);
    }

    /**
     * Typed, read+write access to RouterOS's `/ip/firewall/*` menus
     * (P15) — currently `firewall()->filter()` only, mapping to
     * `/ip/firewall/filter`; see Resources\FirewallResource.
     */
    public function firewall(): FirewallResource
    {
        return new FirewallResource($this->transport, $this->normalizer);
    }

    /**
     * Typed, read+write access to RouterOS's `/ip/dhcp-server*` menus
     * (P16): `dhcp()->servers()` (`/ip/dhcp-server`) and
     * `dhcp()->leases()` (`/ip/dhcp-server/lease`); see
     * Resources\DhcpResource.
     */
    public function dhcp(): DhcpResource
    {
        return new DhcpResource($this->transport, $this->normalizer);
    }

    /**
     * Typed, read+write access to RouterOS's `/ppp/*` menus (P17) —
     * currently `ppp()->secrets()` only, mapping to `/ppp/secret`; see
     * Resources\PppResource and PppSecretResource's security docblock
     * for how PPP passwords are handled.
     */
    public function ppp(): PppResource
    {
        return new PppResource($this->transport, $this->normalizer);
    }

    /**
     * Typed, read+write access to RouterOS's `/queue/*` menus (P18) —
     * currently `queue()->simple()` only, mapping to `/queue/simple`;
     * see Resources\QueueResource.
     */
    public function queue(): QueueResource
    {
        return new QueueResource($this->transport, $this->normalizer);
    }

    /**
     * Typed, read+write access to RouterOS's `/ip/dns` menu (P21) — a
     * singleton settings object (get()/update() only, no list). See
     * Resources\DnsResource's docblock.
     */
    public function dns(): DnsResource
    {
        return new DnsResource($this->transport, $this->normalizer);
    }

    /**
     * Typed, read+write access to RouterOS's `/system/identity` menu
     * (P21) — a singleton settings object (get()/update() only, no
     * list). See Resources\SystemIdentityResource's docblock.
     */
    public function systemIdentity(): SystemIdentityResource
    {
        return new SystemIdentityResource($this->transport, $this->normalizer);
    }

    /**
     * Typed, read+write access to RouterOS's `/user` menu (P22); see
     * Resources\UserResource. Credentials are never returned.
     */
    public function users(): UserResource
    {
        return new UserResource($this->transport, $this->normalizer, $this->username);
    }

    /**
     * Typed, read+write access to RouterOS's `/system/scheduler` menu
     * (P22); see Resources\SchedulerResource. Entries are stored, never
     * executed, by this package.
     */
    public function scheduler(): SchedulerResource
    {
        return new SchedulerResource($this->transport, $this->normalizer);
    }

    /** /ip/hotspot: servers, users, profiles, active, ip-bindings, cookies, walled garden. */
    public function hotspot(): HotspotResource
    {
        return new HotspotResource($this->transport);
    }

    /** /radius servers and /radius/incoming (CoA). */
    public function radius(): RadiusResource
    {
        return new RadiusResource($this->transport);
    }

    /** /system: clock, routerboard, packages, version, reboot. */
    public function system(): SystemResource
    {
        return new SystemResource($this->transport);
    }

    /** Ping and torch, run on the router. */
    public function tools(): ToolsResource
    {
        return new ToolsResource($this->transport);
    }

    /**
     * Any list menu as plain arrays with add/update/remove/upsert, for
     * menus without a typed resource, e.g. record('/interface/vlan').
     *
     * @param list<string> $required
     */
    public function record(string $path, array $required = []): RecordMenu
    {
        (new Menu($this->transport, trim($path, "/"))); // validates the path

        return new RecordMenu($this->transport, '/' . trim($path, '/'), $path, $required);
    }

    /** True when this connection can stream (API transport). */
    public function canStream(): bool
    {
        try {
            ToolsResource::streaming($this->transport);

            return true;
        } catch (\LogicException) {
            return false;
        }
    }

    /**
     * Runs a streaming read command and calls $onRow for each row until
     * it returns false or $seconds pass (API transport only).
     *
     * @param array<string, scalar> $arguments
     * @param callable(array<string, string>): (bool|void) $onRow
     */
    public function stream(string $command, array $arguments, callable $onRow, int $seconds = 30): int
    {
        (new Menu($this->transport, trim($command, '/')));
        \Easybdit\LaravelMikrotik\Support\AttributeValidator::assertSafe($arguments, 'stream');

        return ToolsResource::streaming($this->transport)->listen('/' . trim($command, '/'), $arguments, $onRow, max(1, min($seconds, 3600)));
    }

    /**
     * Live log lines as they are written (/log/print follow-only),
     * optionally only those with $topic (e.g. "pppoe", "error").
     *
     * @param callable(array<string, string>): (bool|void) $onLine
     */
    public function watchLogs(callable $onLine, int $seconds = 30, ?string $topic = null): int
    {
        return $this->stream('/log/print', ['follow-only' => ''], function (array $row) use ($onLine, $topic) {
            if ($topic !== null && !in_array($topic, explode(',', (string) ($row['topics'] ?? '')), true)) {
                return true;
            }

            return $onLine($row);
        }, $seconds);
    }

    /**
     * Live traffic of one interface, about one row per second.
     *
     * @param callable(InterfaceRate): (bool|void) $onRate
     */
    public function watchTraffic(string $interfaceName, callable $onRate, int $seconds = 30): int
    {
        return $this->stream('/interface/monitor-traffic', ['interface' => $interfaceName], function (array $row) use ($onRate) {
            return $onRate($this->normalizer->normalizeInterfaceRate([$row]));
        }, $seconds);
    }
}
