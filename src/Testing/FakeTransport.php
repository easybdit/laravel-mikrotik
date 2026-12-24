<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Testing;

use Easybdit\LaravelMikrotik\Contracts\StreamingTransport;
use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Exceptions\RouterOsException;
use PHPUnit\Framework\Assert;

/**
 * An in-memory router for your own tests, installed by Mikrotik::fake():
 *
 *     $router = Mikrotik::fake([
 *         '/ppp/secret'      => [['name' => 'alice', 'profile' => '10M']],
 *         '/system/resource' => ['version' => '7.16.1', 'board-name' => 'CCR2004'],
 *     ]);
 *     // ... run your code ...
 *     $router->assertSent('put', '/ppp/secret', fn ($body) => $body['name'] === 'bob');
 *     $router->assertNothingWritten();
 *
 * A list menu holds rows (".id" is filled in as *1, *2, ...); a menu
 * given as one associative array is a single-record menu. add/set/
 * remove change the stored rows, so a later read sees them.
 */
final class FakeTransport implements Transport, StreamingTransport
{
    /** @var array<string, list<array<string, string>>|array<string, string>> */
    private array $menus = [];

    /** @var array<string, list<array<string, string>>> */
    private array $streams = [];

    /** @var array<string, array|\Closure> */
    private array $commands = [];

    /** @var list<array{method: string, path: string, body: array}> */
    private array $calls = [];

    private int $nextId = 1;

    /** @param array<string, array> $menus */
    public function __construct(array $menus = [])
    {
        foreach ($menus as $path => $rows) {
            $this->seed($path, $rows);
        }
    }

    /** Replaces a menu's rows (or a single-record menu's values). */
    public function seed(string $path, array $rows): self
    {
        $path = self::path($path);

        if ($rows !== [] && !array_is_list($rows)) {
            $this->menus[$path] = array_map('strval', array_map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $rows));

            return $this;
        }

        $this->menus[$path] = [];
        foreach ($rows as $row) {
            $this->menus[$path][] = $this->stored($row);
        }

        return $this;
    }

    /** Rows a streaming command (e.g. "/log/print") delivers. */
    public function stream(string $command, array $rows): self
    {
        $this->streams[self::path($command)] = $rows;

        return $this;
    }

    /** The reply for a command such as "/ping" or "/system/reboot" (array, or closure taking the body). */
    public function command(string $command, array|\Closure $reply): self
    {
        $this->commands[self::path($command)] = $reply;

        return $this;
    }

    /** Current rows of a menu. */
    public function rows(string $path): array
    {
        return $this->menus[self::path($path)] ?? [];
    }

    /** @return list<array{method: string, path: string, body: array}> */
    public function calls(): array
    {
        return $this->calls;
    }

    // ---- Transport ----------------------------------------------------

    public function get(string $path, array $query = []): array
    {
        $path = self::path($path);
        $this->record('get', $path, $query);

        if (isset($this->menus[$path])) {
            $menu = $this->menus[$path];

            return array_is_list($menu) ? $this->filter($menu, $query) : $menu;
        }

        [$menu, $id] = self::split($path);
        if ($menu !== null && isset($this->menus[$menu]) && array_is_list($this->menus[$menu])) {
            return $this->menus[$menu][$this->indexOf($menu, $id)];
        }

        return [];
    }

    public function getMany(array $requests): array
    {
        $out = [];
        foreach ($requests as $name => $request) {
            $out[$name] = $this->get($request['path'], $request['query'] ?? []);
        }

        return $out;
    }

    public function post(string $path, array $body = []): array
    {
        $path = self::path($path);
        $this->record('post', $path, $body);

        if (isset($this->commands[$path])) {
            return $this->reply($path, $body);
        }

        if (str_ends_with($path, '/print')) {
            $menu = substr($path, 0, -6);
            $rows = $this->menus[$menu] ?? [];
            $filter = [];
            foreach ((array) ($body['.query'] ?? []) as $word) {
                if (str_contains((string) $word, '=') && !str_starts_with((string) $word, '#')) {
                    [$k, $v] = explode('=', (string) $word, 2);
                    $filter[$k] = $v;
                }
            }

            return array_is_list($rows) ? $this->filter($rows, $filter) : [$rows];
        }

        return [];
    }

    public function put(string $path, array $body = []): array
    {
        $path = self::path($path);
        $this->record('put', $path, $body);

        $row = $this->stored($body);
        $this->menus[$path] ??= [];
        $this->menus[$path][] = $row;

        return $row;
    }

    public function patch(string $path, array $body = []): array
    {
        $path = self::path($path);
        $this->record('patch', $path, $body);
        [$menu, $id] = self::split($path);

        if ($menu === null || !isset($this->menus[$menu])) {
            throw $this->notFound($path);
        }

        $i = $this->indexOf($menu, $id);
        foreach ($body as $k => $v) {
            $this->menus[$menu][$i][$k] = self::str($v);
        }

        return $this->menus[$menu][$i];
    }

    public function delete(string $path): array
    {
        $path = self::path($path);
        $this->record('delete', $path, []);
        [$menu, $id] = self::split($path);

        if ($menu === null || !isset($this->menus[$menu])) {
            throw $this->notFound($path);
        }

        array_splice($this->menus[$menu], $this->indexOf($menu, $id), 1);

        return [];
    }

    public function postWrite(string $path, array $body = []): array
    {
        $path = self::path($path);
        $this->record('postWrite', $path, $body);

        if (isset($this->commands[$path])) {
            return $this->reply($path, $body);
        }

        // "/system/identity/set" on a single-record menu.
        if (str_ends_with($path, '/set')) {
            $menu = substr($path, 0, -4);
            if (isset($this->menus[$menu]) && !array_is_list($this->menus[$menu])) {
                foreach ($body as $k => $v) {
                    $this->menus[$menu][$k] = self::str($v);
                }
            } elseif (!isset($this->menus[$menu])) {
                $this->menus[$menu] = array_map([self::class, 'str'], $body);
            }
        }

        return [];
    }

    public function listen(string $command, array $arguments, callable $onRow, int $maxSeconds = 30): int
    {
        $command = self::path($command);
        $this->record('listen', $command, $arguments);
        $count = 0;

        foreach ($this->streams[$command] ?? [] as $row) {
            $count++;
            if ($onRow(array_map([self::class, 'str'], $row)) === false) {
                break;
            }
        }

        return $count;
    }

    // ---- assertions ---------------------------------------------------

    /** @param (\Closure(array): bool)|null $where receives the body/query */
    public function assertSent(string $method, string $path, ?\Closure $where = null): void
    {
        Assert::assertNotEmpty($this->matching($method, $path, $where), "No [{$method}] to [{$path}] was sent to the fake router.");
    }

    public function assertNotSent(string $method, string $path, ?\Closure $where = null): void
    {
        Assert::assertEmpty($this->matching($method, $path, $where), "An unexpected [{$method}] to [{$path}] was sent to the fake router.");
    }

    public function assertSentCount(int $count): void
    {
        Assert::assertCount($count, $this->calls);
    }

    /** No add/set/remove or write command reached the router. */
    public function assertNothingWritten(): void
    {
        $writes = array_filter($this->calls, fn ($c) => in_array($c['method'], ['put', 'patch', 'delete', 'postWrite'], true));
        Assert::assertEmpty($writes, 'The fake router received writes: ' . implode(', ', array_map(fn ($c) => "{$c['method']} {$c['path']}", $writes)));
    }

    // ---- internals ----------------------------------------------------

    private function matching(string $method, string $path, ?\Closure $where): array
    {
        $path = self::path($path);

        return array_filter($this->calls, fn ($c) => $c['method'] === $method && $c['path'] === $path && ($where === null || $where($c['body'])));
    }

    private function record(string $method, string $path, array $body): void
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'body' => $body];
    }

    private function reply(string $path, array $body): array
    {
        $reply = $this->commands[$path];

        return $reply instanceof \Closure ? $reply($body) : $reply;
    }

    private function stored(array $row): array
    {
        $row = array_map([self::class, 'str'], $row);
        $row['.id'] ??= '*' . strtoupper(dechex($this->nextId++));

        return ['.id' => $row['.id']] + $row;
    }

    private function filter(array $rows, array $query): array
    {
        return array_values(array_filter($rows, function (array $row) use ($query) {
            foreach ($query as $k => $v) {
                if (($row[$k] ?? null) !== self::str($v)) {
                    return false;
                }
            }

            return true;
        }));
    }

    private function indexOf(string $menu, string $id): int
    {
        foreach ($this->menus[$menu] as $i => $row) {
            if (($row['.id'] ?? null) === $id || ($row['name'] ?? null) === $id) {
                return $i;
            }
        }

        throw $this->notFound("{$menu}/{$id}");
    }

    private function notFound(string $path): RouterOsException
    {
        return new RouterOsException("MikroTik router at [fake] returned an error: no such item ({$path}).", 404, null);
    }

    private static function str(mixed $v): string
    {
        return is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
    }

    private static function path(string $path): string
    {
        return '/' . trim($path, '/');
    }

    /** @return array{0: ?string, 1: string} */
    private static function split(string $path): array
    {
        $pos = strrpos($path, '/');

        return ($pos === false || $pos === 0) ? [null, $path] : [substr($path, 0, $pos), substr($path, $pos + 1)];
    }
}
