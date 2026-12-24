<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Connection;

use Easybdit\LaravelMikrotik\DTO\PollResult;
use Easybdit\LaravelMikrotik\Exceptions\InvalidConfigurationException;
use Easybdit\LaravelMikrotik\Exceptions\MikrotikException;
use Easybdit\LaravelMikrotik\Support\ResponseNormalizer;
use Easybdit\LaravelMikrotik\Transport\ApiTransport;
use Easybdit\LaravelMikrotik\Transport\AutoTransport;
use Easybdit\LaravelMikrotik\Transport\ReadOnlyTransport;
use Easybdit\LaravelMikrotik\Transport\RestTransport;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Resolves named connections defined under config('mikrotik.connections'),
 * mirroring the same "named connection" idiom Laravel itself uses for
 * config('database.connections') — see Illuminate\Support\Manager, which
 * this class deliberately follows the spirit of without inheriting from
 * it, since Manager is built around "one driver type per app" (like
 * Cache/Queue) rather than "many named instances of the same driver"
 * (like Database), which is what multiple routers actually need.
 */
final class ConnectionManager
{
    /** @var array<string, RouterConnection> */
    private array $resolved = [];

    /** @var (\Closure(string, array<string, mixed>): \Easybdit\LaravelMikrotik\Contracts\Transport)|null */
    private ?\Closure $transportOverride = null;

    public function __construct(private readonly ConfigRepository $config)
    {
    }

    /**
     * Resolve (and cache) a named connection. Omit $name to use the
     * connection configured as config('mikrotik.default').
     */
    public function connection(?string $name = null): RouterConnection
    {
        $name ??= $this->getDefaultConnectionName();

        return $this->resolved[$name] ??= $this->makeConnection($name);
    }

    /**
     * Names of every connection defined under config('mikrotik.connections').
     *
     * @return list<string>
     */
    public function connectionNames(): array
    {
        $connections = $this->config->get('mikrotik.connections', []);

        return is_array($connections) ? array_map('strval', array_keys($connections)) : [];
    }

    /**
     * P24: reads several routers one after another (each router's own
     * three reads are still concurrent, see RouterConnection::pollAll()).
     * Concurrency is deliberately bounded at one router at a time: each
     * router already fans out three requests, and polling routers in
     * parallel would need a cross-transport request pool this package's
     * Transport contract does not have. Results are keyed and ordered
     * exactly like $names (duplicates collapsed, first occurrence wins);
     * omit $names to poll every configured connection. A
     * MikrotikException from one router (unreachable, auth rejected,
     * unknown/misconfigured connection, ...) is captured in that
     * router's PollResult and never stops the others.
     *
     * @param list<string>|null $names
     * @return array<string, PollResult>
     */
    public function pollMany(?array $names = null): array
    {
        $results = [];

        foreach (array_unique($names ?? $this->connectionNames()) as $name) {
            try {
                $results[$name] = new PollResult($name, $this->connection($name)->pollAll(), null);
            } catch (MikrotikException $e) {
                $results[$name] = new PollResult($name, null, $e);
            }
        }

        return $results;
    }

    public function getDefaultConnectionName(): string
    {
        return (string) $this->config->get('mikrotik.default', 'default');
    }

    /**
     * A connection built from an array at runtime instead of
     * config/mikrotik.php, e.g. for routers stored in your database:
     *
     *     Mikrotik::connect([
     *         'transport' => 'api', 'host' => $nas->ip, 'port' => $nas->api_port,
     *         'username' => $nas->api_username, 'password' => $nas->api_password,
     *         'read_only' => $nas->api_read_only,
     *     ]);
     *
     * Takes the same keys as a config entry. Not cached: each call
     * returns a new connection (and, for 'api', a new TCP session).
     *
     * @param array<string, mixed> $config
     */
    public function connect(array $config, string $name = 'runtime'): RouterConnection
    {
        return $this->buildConnection($name, $config);
    }

    /** Forgets cached connections (closing their API sessions). */
    public function purge(?string $name = null): void
    {
        if ($name === null) {
            $this->resolved = [];

            return;
        }

        unset($this->resolved[$name]);
    }

    /**
     * Test helper behind Mikrotik::fake(): every connection resolved
     * from now on uses the given transport.
     *
     * @internal
     */
    public function useTransport(?\Closure $factory): void
    {
        $this->transportOverride = $factory;
        $this->resolved = [];
    }

    private function makeConnection(string $name): RouterConnection
    {
        $config = $this->config->get("mikrotik.connections.{$name}");

        if (!is_array($config)) {
            throw InvalidConfigurationException::unknownConnection($name);
        }

        return $this->buildConnection($name, $config);
    }

    /** @param array<string, mixed> $config */
    private function buildConnection(string $name, array $config): RouterConnection
    {
        $transportName = (string) ($config['transport'] ?? 'rest');

        if (!in_array($transportName, ['rest', 'api', 'auto'], true)) {
            throw InvalidConfigurationException::unsupportedTransport($name, $transportName);
        }

        foreach (['host', 'username', 'password'] as $requiredKey) {
            if (!array_key_exists($requiredKey, $config) || $config[$requiredKey] === null) {
                throw InvalidConfigurationException::missingKey($name, $requiredKey);
            }
        }

        $host = (string) $config['host'];
        if ($host === '' || preg_match('/[\s\/]/', $host) === 1) {
            throw InvalidConfigurationException::invalidValue($name, 'host', 'a host name or IP address is expected');
        }

        if ($this->transportOverride !== null) {
            $transport = ($this->transportOverride)($name, $config);
        } else {
            $transport = match ($transportName) {
                'rest' => $this->restTransport($config),
                'api'  => $this->apiTransport($config),
                'auto' => new AutoTransport(
                    fn () => $this->apiTransport($config),
                    fn () => $this->restTransport(['port' => $config['rest_port'] ?? 443] + $config),
                ),
            };
        }

        if (self::flag($config['read_only'] ?? false, false)) {
            $transport = new ReadOnlyTransport($transport, $name);
        }

        return new RouterConnection($name, $transport, new ResponseNormalizer(), (string) $config['username']);
    }

    /** @param array<string, mixed> $config */
    private function restTransport(array $config): RestTransport
    {
        $retry = is_array($config['retry'] ?? null) ? $config['retry'] : [];

        return new RestTransport(
            host: (string) $config['host'],
            port: (int) ($config['port'] ?? 443),
            username: (string) $config['username'],
            password: (string) $config['password'],
            verifyTls: self::flag($config['verify_tls'] ?? true, true),
            // Clamped, not passed through raw (P11): Guzzle treats a 0
            // timeout as "wait forever"; the upper bound sits just above
            // RouterOS REST's own ~60s command timeout.
            timeoutSeconds: self::clamp((int) ($config['timeout'] ?? 10), min: 1, max: 120),
            retryTimes: self::clamp((int) ($retry['times'] ?? 0), min: 0, max: 10),
            retrySleepMilliseconds: self::clamp((int) ($retry['sleep'] ?? 0), min: 0, max: 30000),
        );
    }

    /** @param array<string, mixed> $config */
    private function apiTransport(array $config): ApiTransport
    {
        $retry = is_array($config['retry'] ?? null) ? $config['retry'] : [];
        $tls = self::flag($config['tls'] ?? false, false);
        $port = (int) ($config['api_port'] ?? $config['port'] ?? ($tls ? 8729 : 8728));

        return new ApiTransport(
            host: (string) $config['host'],
            port: self::clamp($port, min: 1, max: 65535),
            username: (string) $config['username'],
            password: (string) $config['password'],
            tls: $tls,
            verifyTls: self::flag($config['verify_tls'] ?? true, true),
            timeoutSeconds: self::clamp((int) ($config['timeout'] ?? 10), min: 1, max: 120),
            retryTimes: self::clamp((int) ($retry['times'] ?? 0), min: 0, max: 10),
            retrySleepMilliseconds: self::clamp((int) ($retry['sleep'] ?? 0), min: 0, max: 30000),
        );
    }

    /**
     * Reads a yes/no config value. Anything unclear keeps the safe
     * default, so a typo can never switch TLS verification off.
     */
    private static function flag(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        $v = strtolower(trim((string) $value));
        if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return $default;
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
