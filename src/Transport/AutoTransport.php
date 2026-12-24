<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Transport;

use Easybdit\LaravelMikrotik\Contracts\StreamingTransport;
use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Exceptions\ConnectionException;

/**
 * `transport: auto` — tries the API service first (works on RouterOS
 * v6 and v7) and, only if it cannot be reached at all, the REST API.
 * The choice is made once, on the first call, and kept.
 *
 * Only a connection failure causes the switch. A rejected login or a
 * RouterOS error is reported as is, never retried on the other side.
 */
final class AutoTransport implements Transport, StreamingTransport
{
    private ?Transport $chosen = null;

    /**
     * @param \Closure(): Transport $primary
     * @param \Closure(): Transport $fallback
     */
    public function __construct(
        private readonly \Closure $primary,
        private readonly \Closure $fallback,
    ) {
    }

    /** The transport in use, once the first call has decided it. */
    public function chosen(): ?Transport
    {
        return $this->chosen;
    }

    public function get(string $path, array $query = []): array
    {
        return $this->call(fn (Transport $t) => $t->get($path, $query));
    }

    public function getMany(array $requests): array
    {
        return $this->call(fn (Transport $t) => $t->getMany($requests));
    }

    public function post(string $path, array $body = []): array
    {
        return $this->call(fn (Transport $t) => $t->post($path, $body));
    }

    public function put(string $path, array $body = []): array
    {
        return $this->call(fn (Transport $t) => $t->put($path, $body));
    }

    public function patch(string $path, array $body = []): array
    {
        return $this->call(fn (Transport $t) => $t->patch($path, $body));
    }

    public function delete(string $path): array
    {
        return $this->call(fn (Transport $t) => $t->delete($path));
    }

    public function postWrite(string $path, array $body = []): array
    {
        return $this->call(fn (Transport $t) => $t->postWrite($path, $body));
    }

    public function listen(string $command, array $arguments, callable $onRow, int $maxSeconds = 30): int
    {
        $this->decide();

        if (!$this->chosen instanceof StreamingTransport) {
            throw new \LogicException('Streaming needs the API transport; this router answered on REST only.');
        }

        return $this->chosen->listen($command, $arguments, $onRow, $maxSeconds);
    }

    private function call(\Closure $call): array
    {
        $this->decide();

        return $call($this->chosen);
    }

    /**
     * The probe is a harmless read (/system/identity), so a write is
     * never sent twice while deciding.
     */
    private function decide(): void
    {
        if ($this->chosen !== null) {
            return;
        }

        $primary = ($this->primary)();

        try {
            $primary->get('/system/identity');
            $this->chosen = $primary;
        } catch (ConnectionException) {
            $this->chosen = ($this->fallback)();
        }
    }
}
