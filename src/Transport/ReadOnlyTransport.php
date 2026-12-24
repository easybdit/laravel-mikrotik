<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Transport;

use Easybdit\LaravelMikrotik\Contracts\StreamingTransport;
use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Exceptions\UnsafeOperationException;

/**
 * Wraps any transport and refuses every write (add/set/remove and
 * write commands such as reboot). Used for connections configured with
 * `read_only: true`. Read commands sent through post() are limited to a
 * short allow-list, so a write cannot slip through as a "read".
 */
final class ReadOnlyTransport implements Transport, StreamingTransport
{
    /** Last path segment of the commands post()/listen() may run. */
    private const READ_COMMANDS = [
        'print', 'monitor', 'monitor-traffic', 'ping', 'torch', 'getall', 'export', 'listen',
    ];

    public function __construct(
        private readonly Transport $inner,
        private readonly string $connectionName,
    ) {
    }

    public function inner(): Transport
    {
        return $this->inner;
    }

    public function get(string $path, array $query = []): array
    {
        return $this->inner->get($path, $query);
    }

    public function getMany(array $requests): array
    {
        return $this->inner->getMany($requests);
    }

    public function post(string $path, array $body = []): array
    {
        $this->assertReadCommand($path);

        return $this->inner->post($path, $body);
    }

    public function put(string $path, array $body = []): array
    {
        throw UnsafeOperationException::readOnly($this->connectionName, "add on {$path}");
    }

    public function patch(string $path, array $body = []): array
    {
        throw UnsafeOperationException::readOnly($this->connectionName, "set on {$path}");
    }

    public function delete(string $path): array
    {
        throw UnsafeOperationException::readOnly($this->connectionName, "remove on {$path}");
    }

    public function postWrite(string $path, array $body = []): array
    {
        throw UnsafeOperationException::readOnly($this->connectionName, "command {$path}");
    }

    public function listen(string $command, array $arguments, callable $onRow, int $maxSeconds = 30): int
    {
        $this->assertReadCommand($command);

        if (!$this->inner instanceof StreamingTransport) {
            throw new \LogicException('The underlying transport cannot stream.');
        }

        return $this->inner->listen($command, $arguments, $onRow, $maxSeconds);
    }

    private function assertReadCommand(string $path): void
    {
        $last = basename('/' . trim($path, '/'));

        if (!in_array($last, self::READ_COMMANDS, true)) {
            throw UnsafeOperationException::readOnly($this->connectionName, "command {$path}");
        }
    }
}
