<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Transport\Api;

use Easybdit\LaravelMikrotik\Exceptions\ConnectionException;

/**
 * Plain TCP (port 8728) or TLS (port 8729) socket to RouterOS's API
 * service, built on PHP's own stream functions (no extension needed).
 */
final class StreamSocket implements Socket
{
    /** @var resource|null */
    private $stream;

    private function __construct(
        $stream,
        private readonly string $hostLabel,
        private readonly int $timeoutSeconds,
    ) {
        $this->stream = $stream;
    }

    public static function open(
        string $host,
        int $port,
        bool $tls,
        bool $verifyTls,
        int $timeoutSeconds,
    ): self {
        $label = "{$host}:{$port}";
        $context = stream_context_create($tls ? ['ssl' => [
            'verify_peer'       => $verifyTls,
            'verify_peer_name'  => $verifyTls,
            'allow_self_signed' => !$verifyTls,
            // RouterOS's API-SSL without a certificate only offers
            // anonymous ciphers; they are allowed only when the caller
            // turned verification off on purpose.
            'ciphers'           => $verifyTls ? 'DEFAULT' : 'DEFAULT:ADH:@SECLEVEL=0',
        ]] : []);

        $target = ($tls ? 'tls://' : 'tcp://') . (str_contains($host, ':') ? "[{$host}]" : $host) . ':' . $port;
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client($target, $errno, $errstr, $timeoutSeconds, STREAM_CLIENT_CONNECT, $context);

        if ($stream === false) {
            if ($errno === 110 || str_contains(strtolower($errstr), 'timed out')) {
                throw ConnectionException::timedOut($label, $timeoutSeconds);
            }

            throw ConnectionException::unreachable($label, new \RuntimeException($errstr !== '' ? $errstr : 'connect failed'));
        }

        stream_set_timeout($stream, $timeoutSeconds);

        return new self($stream, $label, $timeoutSeconds);
    }

    public function write(string $bytes): void
    {
        $this->assertOpen();
        $total = strlen($bytes);
        $sent = 0;

        while ($sent < $total) {
            $n = @fwrite($this->stream, substr($bytes, $sent));
            if ($n === false || $n === 0) {
                $this->close();
                throw ConnectionException::unreachable($this->hostLabel, new \RuntimeException('write failed'));
            }
            $sent += $n;
        }
    }

    public function read(int $length): string
    {
        $this->assertOpen();
        $buffer = '';

        while (strlen($buffer) < $length) {
            $chunk = @fread($this->stream, $length - strlen($buffer));
            $meta = stream_get_meta_data($this->stream);

            if (!empty($meta['timed_out'])) {
                $this->close();
                throw ConnectionException::timedOut($this->hostLabel, $this->timeoutSeconds);
            }

            if ($chunk === false || ($chunk === '' && feof($this->stream))) {
                $this->close();
                throw ConnectionException::unreachable($this->hostLabel, new \RuntimeException('connection closed by router'));
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }
        $this->stream = null;
    }

    public function isOpen(): bool
    {
        return is_resource($this->stream);
    }

    public function __destruct()
    {
        $this->close();
    }

    private function assertOpen(): void
    {
        if (!is_resource($this->stream)) {
            throw ConnectionException::unreachable($this->hostLabel, new \RuntimeException('socket is closed'));
        }
    }
}
