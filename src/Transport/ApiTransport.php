<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Transport;

use Easybdit\LaravelMikrotik\Contracts\StreamingTransport;
use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Exceptions\AuthenticationException;
use Easybdit\LaravelMikrotik\Exceptions\ConnectionException;
use Easybdit\LaravelMikrotik\Exceptions\MalformedResponseException;
use Easybdit\LaravelMikrotik\Exceptions\RouterOsException;
use Easybdit\LaravelMikrotik\Support\SecretRedactor;
use Easybdit\LaravelMikrotik\Transport\Api\Protocol;
use Easybdit\LaravelMikrotik\Transport\Api\Socket;
use Easybdit\LaravelMikrotik\Transport\Api\StreamSocket;

/**
 * Talks to RouterOS's API service: port 8728 (plain) or 8729 (TLS,
 * "api-ssl"). Works on RouterOS v6 and v7 (REST needs v7.1+).
 *
 * It speaks the same Transport contract as RestTransport, taking the
 * same REST-style paths, so every resource in this package works
 * unchanged on either transport:
 *
 *  - get("/ppp/secret", [filters])  -> /ppp/secret/print ?name=x
 *  - get("/ppp/secret/*1")          -> /ppp/secret/print ?.id=*1 (one row)
 *  - post("/x/print", [.query, .proplist, args]) -> /x/print ...
 *  - put("/x", attrs)               -> /x/add, then the new row
 *  - patch("/x/*1", attrs)          -> /x/set, then the updated row
 *  - delete("/x/*1")                -> /x/remove
 *  - postWrite("/system/identity/set", attrs) -> that command
 *
 * One TCP connection is opened on first use and kept for this object's
 * lifetime. Login uses the RouterOS 6.43+ method and falls back to the
 * older challenge method when the router asks for it. The password is
 * never logged and is scrubbed from any error text.
 *
 * Reads may be retried (opt-in, transient connection failures only);
 * writes never are, exactly like RestTransport.
 */
class ApiTransport implements Transport, StreamingTransport
{
    /** Menus that hold one record, not a list; REST returns an object for these. */
    private const SINGLETONS = [
        '/system/resource', '/system/identity', '/system/clock', '/system/routerboard',
        '/system/license', '/system/note', '/system/ntp/client', '/system/ntp/server',
        '/ip/dns', '/ip/settings', '/ip/proxy', '/ip/cloud', '/ip/ssh', '/ip/upnp',
        '/ip/socks', '/ip/firewall/connection/tracking', '/ipv6/settings', '/ppp/aaa',
        '/radius/incoming', '/snmp', '/system/logging/action', '/user/aaa',
        '/system/routerboard/settings', '/tool/romon', '/tool/mac-server',
        '/tool/bandwidth-server', '/certificate/settings',
    ];

    private ?Socket $socket = null;

    private int $tagCounter = 0;

    /** @var (\Closure(): Socket)|null */
    private readonly ?\Closure $socketFactory;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        private readonly string $password,
        private readonly bool $tls = false,
        private readonly bool $verifyTls = true,
        private readonly int $timeoutSeconds = 10,
        private readonly int $retryTimes = 0,
        private readonly int $retrySleepMilliseconds = 0,
        ?\Closure $socketFactory = null,
    ) {
        $this->socketFactory = $socketFactory;
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    public function disconnect(): void
    {
        $this->socket?->close();
        $this->socket = null;
    }

    // ---- Transport ----------------------------------------------------

    public function get(string $path, array $query = []): array
    {
        $path = self::normalizePath($path);

        return $this->read(fn () => $this->getNow($path, $query));
    }

    public function getMany(array $requests): array
    {
        $results = [];
        foreach ($requests as $name => $request) {
            $results[$name] = $this->get($request['path'], $request['query'] ?? []);
        }

        return $results;
    }

    public function post(string $path, array $body = []): array
    {
        $path = self::normalizePath($path);
        $words = [];

        if (isset($body['.query']) && is_array($body['.query'])) {
            foreach ($body['.query'] as $word) {
                $words[] = '?' . $word;
            }
        }
        unset($body['.query']);

        if (isset($body['.proplist'])) {
            $words[] = '=.proplist=' . (is_array($body['.proplist']) ? implode(',', $body['.proplist']) : $body['.proplist']);
        }
        unset($body['.proplist']);

        $words = array_merge(self::attributeWords($body), $words);

        return $this->read(fn () => $this->rowsOrRet($this->command($path, $words)));
    }

    public function put(string $path, array $body = []): array
    {
        $path = self::normalizePath($path);
        $reply = $this->command($path . '/add', self::attributeWords($body));
        $id = $reply['ret'];

        if ($id === null || $id === '') {
            return [];
        }

        $rows = $this->command($path . '/print', ['?.id=' . $id])['rows'];

        return $rows[0] ?? ['.id' => $id];
    }

    public function patch(string $path, array $body = []): array
    {
        [$menu, $id] = self::splitIdentifier(self::normalizePath($path));
        $this->command($menu . '/set', array_merge([self::idWord($id)], self::attributeWords($body)));

        // Renamed by name: look it up under its new name.
        $lookup = (!str_starts_with($id, '*') && isset($body['name']) && is_scalar($body['name'])) ? (string) $body['name'] : $id;

        return $this->findOne($menu, $lookup);
    }

    public function delete(string $path): array
    {
        [$menu, $id] = self::splitIdentifier(self::normalizePath($path));
        $this->command($menu . '/remove', [self::idWord($id)]);

        return [];
    }

    public function postWrite(string $path, array $body = []): array
    {
        return $this->rowsOrRet($this->command(self::normalizePath($path), self::attributeWords($body)));
    }

    // ---- Streaming ----------------------------------------------------

    public function listen(string $command, array $arguments, callable $onRow, int $maxSeconds = 30): int
    {
        $socket = $this->socket();
        $tag = 'l' . (++$this->tagCounter);
        $socket->write(Protocol::encodeSentence(array_merge(
            [self::normalizePath($command)],
            self::attributeWords($arguments),
            ['.tag=' . $tag],
        )));

        $deadline = microtime(true) + max(1, $maxSeconds);
        $count = 0;
        $cancelTag = null;
        $listenDone = false;
        $cancelDone = false;
        $error = null;

        // Wait for both the command's own !done and, if we cancelled,
        // the /cancel's !done, so no stray reply is left on the socket
        // for the next command to read.
        while (!$listenDone || ($cancelTag !== null && !$cancelDone)) {
            $reply = Protocol::parseReply(Protocol::readSentence($socket, $this->hostLabel()));

            if ($reply['type'] === '!fatal') {
                $this->disconnect();
                throw ConnectionException::unreachable($this->hostLabel(), new \RuntimeException($this->scrub($reply['attributes']['message'] ?? 'fatal')));
            }

            if ($cancelTag !== null && $reply['tag'] === $cancelTag) {
                if ($reply['type'] === '!done') {
                    $cancelDone = true;
                }
                continue;
            }

            if ($reply['tag'] !== $tag) {
                continue;
            }

            if ($reply['type'] === '!re' && $cancelTag === null) {
                $count++;
                $keepGoing = $onRow($reply['attributes']);
                if ($keepGoing === false || microtime(true) >= $deadline) {
                    $cancelTag = 'c' . (++$this->tagCounter);
                    $socket->write(Protocol::encodeSentence(['/cancel', '=tag=' . $tag, '.tag=' . $cancelTag]));
                }
                continue;
            }

            if ($reply['type'] === '!trap') {
                // "interrupted" is RouterOS confirming our own /cancel.
                if ($cancelTag === null) {
                    $error = $reply['attributes'];
                }
                continue;
            }

            if ($reply['type'] === '!done') {
                $listenDone = true;
            }
        }

        if ($error !== null) {
            throw $this->routerOsError($error);
        }

        return $count;
    }

    // ---- internals ----------------------------------------------------

    /**
     * @param array<string, scalar> $query
     * @return array<string|int, mixed>
     */
    private function getNow(string $path, array $query): array
    {
        [$parent, $last] = self::splitLast($path);

        if ($parent !== null && str_starts_with($last, '*')) {
            return $this->findOne($parent, $last);
        }

        try {
            $rows = $this->command($path . '/print', self::queryWords($query))['rows'];
        } catch (RouterOsException $e) {
            // "/interface/ether1": REST lets a name stand in for the id.
            if ($parent !== null && $query === [] && self::isNoSuchCommand($e)) {
                return $this->findOne($parent, $last);
            }
            throw $e;
        }

        // A one-record menu (no ".id"), e.g. /system/resource, or
        // /system/health on RouterOS v6: REST gives an object here.
        if (in_array($path, self::SINGLETONS, true) || (count($rows) === 1 && !array_key_exists('.id', $rows[0]))) {
            return $rows[0] ?? [];
        }

        return $rows;
    }

    /** @return array<string, string> */
    private function findOne(string $menu, string $id): array
    {
        $field = str_starts_with($id, '*') ? '.id' : 'name';
        $rows = $this->command($menu . '/print', ["?{$field}={$id}"])['rows'];

        if ($rows === []) {
            throw new RouterOsException(
                "MikroTik router at [{$this->hostLabel()}] returned an error: no such item [{$id}] in {$menu} (API).",
                404,
                null,
            );
        }

        return $rows[0];
    }

    /**
     * Sends one command and collects its reply.
     *
     * @param list<string> $words
     * @return array{rows: list<array<string, string>>, ret: ?string}
     */
    private function command(string $command, array $words): array
    {
        $socket = $this->socket();
        $socket->write(Protocol::encodeSentence(array_merge([$command], $words)));

        $rows = [];
        $ret = null;
        $error = null;

        while (true) {
            $reply = Protocol::parseReply(Protocol::readSentence($socket, $this->hostLabel()));

            switch ($reply['type']) {
                case '!re':
                    $rows[] = $reply['attributes'];
                    break;
                case '!trap':
                    $error ??= $reply['attributes'];
                    break;
                case '!fatal':
                    $this->disconnect();
                    throw ConnectionException::unreachable(
                        $this->hostLabel(),
                        new \RuntimeException($this->scrub($reply['attributes']['message'] ?? 'fatal'))
                    );
                case '!empty':
                    break;
                case '!done':
                    $ret = $reply['attributes']['ret'] ?? null;
                    if ($error !== null) {
                        throw $this->routerOsError($error);
                    }

                    return ['rows' => $rows, 'ret' => $ret];
                default:
                    throw MalformedResponseException::invalidApiReply($this->hostLabel(), 'unknown reply type');
            }
        }
    }

    /** @param array{rows: list<array<string, string>>, ret: ?string} $reply */
    private function rowsOrRet(array $reply): array
    {
        if ($reply['rows'] === [] && $reply['ret'] !== null) {
            return ['ret' => $reply['ret']];
        }

        return $reply['rows'];
    }

    private function socket(): Socket
    {
        if ($this->socket !== null && $this->socket->isOpen()) {
            return $this->socket;
        }

        $socket = $this->socketFactory !== null
            ? ($this->socketFactory)()
            : StreamSocket::open($this->host, $this->port, $this->tls, $this->verifyTls, $this->timeoutSeconds);

        $this->login($socket);

        return $this->socket = $socket;
    }

    private function login(Socket $socket): void
    {
        $socket->write(Protocol::encodeSentence(['/login', '=name=' . $this->username, '=password=' . $this->password]));
        $reply = $this->loginReply($socket);

        // RouterOS before 6.43 answers with a challenge instead.
        $challenge = $reply['ret'] ?? null;
        if (is_string($challenge) && preg_match('/^[0-9a-f]{32}$/i', $challenge) === 1) {
            $response = '00' . md5(chr(0) . $this->password . (string) hex2bin($challenge));
            $socket->write(Protocol::encodeSentence(['/login', '=name=' . $this->username, '=response=' . $response]));
            $this->loginReply($socket);
        }
    }

    /** @return array<string, string> */
    private function loginReply(Socket $socket): array
    {
        $trapped = false;

        while (true) {
            $reply = Protocol::parseReply(Protocol::readSentence($socket, $this->hostLabel()));

            if ($reply['type'] === '!trap') {
                $trapped = true;
                continue;
            }
            if ($reply['type'] === '!fatal') {
                $socket->close();
                throw AuthenticationException::rejectedApi($this->hostLabel());
            }
            if ($reply['type'] === '!done') {
                if ($trapped) {
                    $socket->close();
                    throw AuthenticationException::rejectedApi($this->hostLabel());
                }

                return $reply['attributes'];
            }
        }
    }

    /** Opt-in retry for reads: only when the connection itself failed. */
    private function read(\Closure $call): array
    {
        $attempt = 0;

        while (true) {
            try {
                return $call();
            } catch (ConnectionException $e) {
                $this->disconnect();
                if ($attempt++ >= $this->retryTimes) {
                    throw $e;
                }
                if ($this->retrySleepMilliseconds > 0) {
                    usleep($this->retrySleepMilliseconds * 1000);
                }
            }
        }
    }

    /** @param array<string, string> $trap */
    private function routerOsError(array $trap): RouterOsException
    {
        $message = $this->scrub($trap['message'] ?? 'RouterOS returned an error');
        $category = isset($trap['category']) ? (int) $trap['category'] : 0;

        return new RouterOsException(
            "MikroTik router at [{$this->hostLabel()}] returned an error: {$message} (API).",
            400,
            $category > 0 ? "category {$category}" : null,
        );
    }

    private static function isNoSuchCommand(RouterOsException $e): bool
    {
        $m = strtolower($e->getMessage());

        return str_contains($m, 'no such command') || str_contains($m, 'unknown command');
    }

    private function scrub(string $text): string
    {
        return SecretRedactor::scrubValue(['m' => $text], $this->password)['m'];
    }

    private function hostLabel(): string
    {
        return "{$this->host}:{$this->port}";
    }

    private static function normalizePath(string $path): string
    {
        return '/' . trim($path, '/');
    }

    /** @return array{0: ?string, 1: string} */
    private static function splitLast(string $path): array
    {
        $pos = strrpos($path, '/');
        if ($pos === false || $pos === 0) {
            return [null, ltrim($path, '/')];
        }

        return [substr($path, 0, $pos), substr($path, $pos + 1)];
    }

    /** @return array{0: string, 1: string} */
    private static function splitIdentifier(string $path): array
    {
        [$menu, $id] = self::splitLast($path);

        if ($menu === null || $id === '') {
            throw new \InvalidArgumentException("Path [{$path}] has no record identifier.");
        }

        return [$menu, $id];
    }

    private static function idWord(string $id): string
    {
        return str_starts_with($id, '*') ? '=.id=' . $id : '=numbers=' . $id;
    }

    /**
     * @param array<string, scalar|null> $attributes
     * @return list<string>
     */
    private static function attributeWords(array $attributes): array
    {
        $words = [];
        foreach ($attributes as $key => $value) {
            $words[] = '=' . $key . '=' . self::scalar($value);
        }

        return $words;
    }

    /**
     * @param array<string, scalar|null> $query
     * @return list<string>
     */
    private static function queryWords(array $query): array
    {
        $words = [];
        foreach ($query as $key => $value) {
            $words[] = '?' . $key . '=' . self::scalar($value);
        }

        return $words;
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => '',
            default         => (string) $value,
        };
    }
}
