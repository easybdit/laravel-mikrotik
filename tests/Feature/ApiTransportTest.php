<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Tests\Feature;

use Easybdit\LaravelMikrotik\Connection\ConnectionManager;
use Easybdit\LaravelMikrotik\Exceptions\AuthenticationException;
use Easybdit\LaravelMikrotik\Exceptions\ConnectionException;
use Easybdit\LaravelMikrotik\Exceptions\RouterOsException;
use Easybdit\LaravelMikrotik\Tests\Support\FakeApiSocket;
use Easybdit\LaravelMikrotik\Tests\TestCase;
use Easybdit\LaravelMikrotik\Transport\ApiTransport;

final class ApiTransportTest extends TestCase
{
    private function transport(FakeApiSocket $socket, string $password = 'secret', int $retry = 0, ?\Closure $factory = null): ApiTransport
    {
        return new ApiTransport('10.0.0.1', 8728, 'admin', $password, retryTimes: $retry, socketFactory: $factory ?? fn () => $socket);
    }

    public function test_logs_in_with_the_643_method_and_lists_rows_with_filters(): void
    {
        $socket = FakeApiSocket::router([
            '/ppp/secret/print' => [['!re', '=.id=*1', '=name=alice', '=disabled=false'], ['!done']],
        ]);

        $rows = $this->transport($socket)->get('/ppp/secret', ['name' => 'alice', 'disabled' => false]);

        $this->assertSame([['.id' => '*1', 'name' => 'alice', 'disabled' => 'false']], $rows);
        $this->assertSame(['/login', '=name=admin', '=password=secret'], $socket->sent[0]);
        $this->assertSame(['/ppp/secret/print', '?name=alice', '?disabled=false'], $socket->sent[1]);
    }

    public function test_one_login_per_transport(): void
    {
        $socket = FakeApiSocket::router(['/ip/pool/print' => [['!done']]]);
        $t = $this->transport($socket);
        $t->get('/ip/pool');
        $t->get('/ip/pool');

        $this->assertCount(1, array_filter($socket->sent, fn ($s) => $s[0] === '/login'));
    }

    public function test_wrong_password_is_an_authentication_error_without_the_password(): void
    {
        $socket = FakeApiSocket::router([], password: 'right');

        try {
            $this->transport($socket, 'wrong-pass')->get('/ip/pool');
            $this->fail('expected AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertStringNotContainsString('wrong-pass', $e->getMessage());
        }
    }

    public function test_pre_643_challenge_login(): void
    {
        $challenge = str_repeat('ab', 16);
        $socket = new FakeApiSocket(function (array $s) use ($challenge) {
            if ($s[0] === '/login' && in_array('=password=pw', $s, true)) {
                return [['!done', '=ret=' . $challenge]];
            }
            if ($s[0] === '/login') {
                $expected = '=response=00' . md5(chr(0) . 'pw' . hex2bin($challenge));

                return in_array($expected, $s, true) ? [['!done']] : [['!trap', '=message=bad'], ['!done']];
            }

            return [['!re', '=name=r1'], ['!done']];
        });

        $this->assertSame(['name' => 'r1'], (new ApiTransport('h', 8728, 'admin', 'pw', socketFactory: fn () => $socket))->get('/system/identity'));
    }

    public function test_get_by_id_returns_one_record_and_missing_is_404(): void
    {
        $socket = FakeApiSocket::router([
            '/ppp/secret/print' => fn (array $s) => in_array('?.id=*1', $s, true)
                ? [['!re', '=.id=*1', '=name=alice'], ['!done']]
                : [['!done']],
        ]);
        $t = $this->transport($socket);

        $this->assertSame(['.id' => '*1', 'name' => 'alice'], $t->get('/ppp/secret/*1'));

        try {
            $t->get('/ppp/secret/*9');
            $this->fail('expected RouterOsException');
        } catch (RouterOsException $e) {
            $this->assertSame(404, $e->getRouterOsErrorCode());
        }
    }

    public function test_name_in_place_of_id_falls_back_to_a_name_lookup(): void
    {
        $socket = FakeApiSocket::router([
            '/interface/print' => [['!re', '=.id=*2', '=name=ether1'], ['!done']],
        ]);

        $this->assertSame(['.id' => '*2', 'name' => 'ether1'], $this->transport($socket)->get('/interface/ether1'));
        $this->assertSame(['/interface/print', '?name=ether1'], end($socket->sent));
    }

    public function test_singleton_menu_comes_back_as_an_object_and_resource_works(): void
    {
        $socket = FakeApiSocket::router([
            '/system/resource/print' => [['!re', '=version=6.49.10 (long-term)', '=board-name=CCR1036', '=uptime=1d2h'], ['!done']],
        ]);
        $this->app->make(ConnectionManager::class)->useTransport(fn () => $this->transport($socket));

        $resource = $this->app->make(ConnectionManager::class)->connection()->resource();

        $this->assertSame('CCR1036', $resource->boardName);
    }

    public function test_add_set_remove_map_to_api_commands(): void
    {
        $socket = FakeApiSocket::router([
            '/ppp/secret/add'    => [['!done', '=ret=*A']],
            '/ppp/secret/set'    => [['!done']],
            '/ppp/secret/remove' => [['!done']],
            '/ppp/secret/print'  => [['!re', '=.id=*A', '=name=bob', '=profile=10M'], ['!done']],
        ]);
        $this->app->make(ConnectionManager::class)->useTransport(fn () => $this->transport($socket));
        $secrets = $this->app->make(ConnectionManager::class)->connection()->ppp()->secrets();

        $added = $secrets->add(['name' => 'bob', 'password' => 'p1', 'profile' => '10M']);
        $secrets->disable('*A');
        $secrets->remove('*A');

        $this->assertSame('*A', $added->id);
        $this->assertContains(['/ppp/secret/add', '=name=bob', '=password=p1', '=profile=10M'], $socket->sent);
        $this->assertContains(['/ppp/secret/set', '=.id=*A', '=disabled=true'], $socket->sent);
        $this->assertContains(['/ppp/secret/remove', '=.id=*A'], $socket->sent);
    }

    public function test_set_by_name_uses_numbers_and_finds_the_renamed_row(): void
    {
        $socket = FakeApiSocket::router([
            '/queue/simple/set'   => [['!done']],
            '/queue/simple/print' => fn (array $s) => in_array('?name=new', $s, true)
                ? [['!re', '=.id=*3', '=name=new'], ['!done']] : [['!done']],
        ]);

        $row = $this->transport($socket)->patch('/queue/simple/old', ['name' => 'new']);

        $this->assertSame('*3', $row['.id']);
        $this->assertContains(['/queue/simple/set', '=numbers=old', '=name=new'], $socket->sent);
    }

    public function test_trap_becomes_router_os_exception_with_the_password_scrubbed(): void
    {
        $socket = FakeApiSocket::router([
            '/ppp/secret/add' => [['!trap', '=message=failure: secret with name secret already exists'], ['!done']],
        ]);

        try {
            $this->transport($socket)->put('/ppp/secret', ['name' => 'x']);
            $this->fail('expected RouterOsException');
        } catch (RouterOsException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
            $this->assertStringNotContainsString('name secret', $e->getMessage());
        }
    }

    public function test_post_maps_query_and_proplist(): void
    {
        $socket = FakeApiSocket::router(['/interface/print' => [['!re', '=name=e1'], ['!re', '=name=b1'], ['!done']]]);

        $rows = $this->transport($socket)->post('/interface/print', [
            '.query' => ['type=ether', 'type=bridge', '#|'], '.proplist' => ['name', 'type'], 'stats' => '',
        ]);

        $this->assertCount(2, $rows);
        $this->assertSame(['/interface/print', '=stats=', '?type=ether', '?type=bridge', '?#|', '=.proplist=name,type'], end($socket->sent));
    }

    public function test_fatal_reply_is_a_connection_error(): void
    {
        $socket = FakeApiSocket::router(['/ip/pool/print' => [['!fatal', 'session terminated on request']]]);

        $this->expectException(ConnectionException::class);
        $this->transport($socket)->get('/ip/pool');
    }

    public function test_reads_retry_on_connection_failure_but_writes_never_do(): void
    {
        $calls = 0;
        $good = FakeApiSocket::router(['/ip/pool/print' => [['!done']], '/ip/pool/add' => [['!done', '=ret=*1']]]);
        $factory = function () use (&$calls, $good) {
            if (++$calls === 1) {
                throw ConnectionException::timedOut('10.0.0.1:8728', 1);
            }

            return $good;
        };

        $this->assertSame([], $this->transport($good, retry: 2, factory: $factory)->get('/ip/pool'));
        $this->assertSame(2, $calls);

        $calls = 0;
        $this->expectException(ConnectionException::class);
        $this->transport($good, retry: 2, factory: $factory)->put('/ip/pool', ['name' => 'p']);
    }

    public function test_listen_streams_rows_and_cancels_when_told_to_stop(): void
    {
        $socket = new FakeApiSocket(function (array $s) {
            if ($s[0] === '/login') {
                return [['!done']];
            }
            if ($s[0] === '/log/print') {
                $tag = substr(end($s), 5);

                return [['!re', '=message=one', ".tag={$tag}"], ['!re', '=message=two', ".tag={$tag}"], ['!re', '=message=three', ".tag={$tag}"]];
            }
            if ($s[0] === '/cancel') {
                $tag = substr($s[1], 5);
                $own = substr($s[2], 5);

                // RouterOS may answer the /cancel before the cancelled command.
                return [['!done', ".tag={$own}"], ['!trap', '=category=2', '=message=interrupted', ".tag={$tag}"], ['!done', ".tag={$tag}"]];
            }

            return [['!done']];
        });

        $seen = [];
        $count = $this->transport($socket)->listen('/log/print', ['follow' => ''], function (array $row) use (&$seen) {
            $seen[] = $row['message'];

            return count($seen) < 2;
        });

        $this->assertSame(['one', 'two'], $seen);
        $this->assertSame(2, $count);
        $this->assertSame('/cancel', $socket->sent[2][0]);
    }

    public function test_listen_leaves_the_socket_clean_for_the_next_command(): void
    {
        $socket = new FakeApiSocket(function (array $s) {
            $tagOf = fn (array $s) => substr((string) current(array_filter($s, fn ($w) => str_starts_with($w, '.tag='))), 5);

            return match ($s[0]) {
                '/login'                => [['!done']],
                '/interface/monitor-traffic' => [['!re', '=rx-bits-per-second=100', '.tag=' . $tagOf($s)]],
                '/cancel'               => [['!trap', '=message=interrupted', '.tag=' . substr($s[1], 5)], ['!done', '.tag=' . substr($s[1], 5)], ['!done', '.tag=' . $tagOf($s)]],
                '/system/identity/print' => [['!re', '=name=core'], ['!done']],
                default                 => [['!done']],
            };
        });
        $t = $this->transport($socket);

        $this->assertSame(1, $t->listen('/interface/monitor-traffic', ['interface' => 'ether1'], fn () => false));
        $this->assertSame(['name' => 'core'], $t->get('/system/identity'));
    }

    public function test_failed_login_without_a_trailing_done_does_not_hang(): void
    {
        $socket = new FakeApiSocket(fn (array $s) => [['!trap', '=message=cannot log in']]);

        $this->expectException(AuthenticationException::class);
        $this->transport($socket)->get('/ip/pool');
    }

    public function test_default_api_port_ignores_the_rest_default(): void
    {
        config()->set('mikrotik.connections.api1', ['transport' => 'api', 'host' => 'r', 'port' => null, 'username' => 'u', 'password' => 'p']);
        $t = (fn () => $this->transport)->call(\Easybdit\LaravelMikrotik\Facades\Mikrotik::connection('api1'));

        $this->assertSame(8728, (fn () => $this->port)->call($t));
    }
}
