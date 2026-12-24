<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Transport\Api;

/**
 * A byte stream to one RouterOS API service (port 8728, or 8729 with TLS).
 *
 * ApiTransport only talks through this interface, so tests can replace
 * the network with a scripted fake.
 */
interface Socket
{
    public function write(string $bytes): void;

    /** Reads exactly $length bytes, or throws ConnectionException. */
    public function read(int $length): string;

    public function close(): void;

    public function isOpen(): bool;
}
