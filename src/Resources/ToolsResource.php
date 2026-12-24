<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\StreamingTransport;
use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Exceptions\InvalidResourceException;
use Easybdit\LaravelMikrotik\Support\AttributeValidator;
use Easybdit\LaravelMikrotik\Transport\ReadOnlyTransport;

/** Diagnostics run on the router itself: ping and torch. Read-only. */
final class ToolsResource
{
    public function __construct(private readonly Transport $transport)
    {
    }

    /**
     * Pings $address from the router (REST and API).
     *
     * @return array{sent: int, received: int, loss: int, avg_rtt: ?string, replies: list<array<string, mixed>>}
     */
    public function ping(string $address, int $count = 4, ?int $size = null, ?string $interface = null, ?string $srcAddress = null): array
    {
        if ($count < 1 || $count > 100) {
            throw InvalidResourceException::invalidAttribute('ping', 'count must be between 1 and 100.');
        }

        $args = array_filter([
            'address'     => $address,
            'count'       => (string) $count,
            'size'        => $size === null ? null : (string) $size,
            'interface'   => $interface,
            'src-address' => $srcAddress,
        ], fn ($v) => $v !== null);
        AttributeValidator::assertSafe($args, 'ping');

        $raw = $this->transport->post('/ping', $args);
        $rows = array_is_list($raw) ? array_values(array_filter($raw, 'is_array')) : [$raw];
        $last = $rows === [] ? [] : $rows[array_key_last($rows)];

        $sent = (int) ($last['sent'] ?? count($rows));
        $received = (int) ($last['received'] ?? count(array_filter($rows, fn ($r) => isset($r['time']))));

        return [
            'sent'     => $sent,
            'received' => $received,
            'loss'     => isset($last['packet-loss']) ? (int) $last['packet-loss'] : ($sent > 0 ? (int) round(100 * ($sent - $received) / $sent) : 100),
            'avg_rtt'  => isset($last['avg-rtt']) ? (string) $last['avg-rtt'] : null,
            'replies'  => $rows,
        ];
    }

    /**
     * Runs torch on $interface for $seconds and returns every flow row
     * the router reported (API transport only: torch streams).
     *
     * @param array<string, scalar> $options e.g. ['src-address' => '0.0.0.0/0', 'port' => 'any']
     * @return list<array<string, string>>
     */
    public function torch(string $interface, int $seconds = 3, array $options = []): array
    {
        $args = ['interface' => $interface] + $options;
        AttributeValidator::assertSafe($args, 'torch');

        $rows = [];
        self::streaming($this->transport)->listen('/tool/torch', $args, function (array $row) use (&$rows) {
            $rows[] = $row;
        }, max(1, min($seconds, 60)));

        return $rows;
    }

    /** @internal */
    public static function streaming(Transport $transport): StreamingTransport
    {
        $inner = $transport instanceof ReadOnlyTransport ? $transport->inner() : $transport;

        if (!$inner instanceof StreamingTransport || !$transport instanceof StreamingTransport) {
            throw new \LogicException('Live streaming needs the API transport (transport: api); RouterOS REST cannot stream.');
        }

        return $transport;
    }
}
