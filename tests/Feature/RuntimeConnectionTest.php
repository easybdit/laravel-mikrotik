<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Tests\Feature;

use Easybdit\LaravelMikrotik\Connection\ConnectionManager;
use Easybdit\LaravelMikrotik\Exceptions\ConnectionException;
use Easybdit\LaravelMikrotik\Exceptions\InvalidConfigurationException;
use Easybdit\LaravelMikrotik\Exceptions\UnsafeOperationException;
use Easybdit\LaravelMikrotik\Facades\Mikrotik;
use Easybdit\LaravelMikrotik\Tests\Support\FakeApiSocket;
use Easybdit\LaravelMikrotik\Tests\TestCase;
use Easybdit\LaravelMikrotik\Transport\ApiTransport;
use Easybdit\LaravelMikrotik\Transport\AutoTransport;
use Easybdit\LaravelMikrotik\Transport\ReadOnlyTransport;
use Easybdit\LaravelMikrotik\Transport\RestTransport;
use Illuminate\Support\Facades\Http;

final class RuntimeConnectionTest extends TestCase
{
    private function transportOf(object $connection): object
    {
        return (fn () => $this->transport)->call($connection);
    }

    public function test_connect_builds_a_rest_connection_from_an_array(): void
    {
        Http::fake(['https://10.1.1.1:8443/rest/system/identity' => Http::response(['name' => 'pop-1'])]);

        $c = Mikrotik::connect(['host' => '10.1.1.1', 'port' => 8443, 'username' => 'u', 'password' => 'p'], 'nas-7');

        $this->assertSame('nas-7', $c->name());
        $this->assertSame('pop-1', $c->systemIdentity()->get()->name);
    }

    public function test_connect_api_uses_8728_by_default_and_8729_with_tls(): void
    {
        $plain = $this->transportOf(Mikrotik::connect(['transport' => 'api', 'host' => 'r', 'username' => 'u', 'password' => 'p']));
        $tls = $this->transportOf(Mikrotik::connect(['transport' => 'api', 'tls' => true, 'host' => 'r', 'username' => 'u', 'password' => 'p']));
        $custom = $this->transportOf(Mikrotik::connect(['transport' => 'api', 'host' => 'r', 'port' => 5055, 'username' => 'u', 'password' => 'p']));

        $port = fn (object $t) => (fn () => $this->port)->call($t);
        $this->assertInstanceOf(ApiTransport::class, $plain);
        $this->assertSame(8728, $port($plain));
        $this->assertSame(8729, $port($tls));
        $this->assertSame(5055, $port($custom));
    }

    public function test_connect_is_not_cached(): void
    {
        $cfg = ['host' => 'r', 'username' => 'u', 'password' => 'p'];

        $this->assertNotSame(Mikrotik::connect($cfg), Mikrotik::connect($cfg));
    }

    public function test_bad_host_and_unknown_transport_are_rejected(): void
    {
        try {
            Mikrotik::connect(['host' => 'evil.com/x', 'username' => 'u', 'password' => 'p']);
            $this->fail('expected InvalidConfigurationException');
        } catch (InvalidConfigurationException) {
        }

        $this->expectException(InvalidConfigurationException::class);
        Mikrotik::connect(['transport' => 'telnet', 'host' => 'r', 'username' => 'u', 'password' => 'p']);
    }

    public function test_verify_tls_typo_keeps_verification_on(): void
    {
        $t = $this->transportOf(Mikrotik::connect(['host' => 'r', 'username' => 'u', 'password' => 'p', 'verify_tls' => 'flase']));
        $this->assertTrue((fn () => $this->verifyTls)->call($t));

        $t = $this->transportOf(Mikrotik::connect(['host' => 'r', 'username' => 'u', 'password' => 'p', 'verify_tls' => 'false']));
        $this->assertFalse((fn () => $this->verifyTls)->call($t));
    }

    public function test_read_only_connection_reads_but_refuses_every_write(): void
    {
        Http::fake([
            'https://r/rest/ppp/secret' => Http::response([['.id' => '*1', 'name' => 'a']]),
            '*' => Http::response(['should' => 'not be called'], 500),
        ]);

        $c = Mikrotik::connect(['host' => 'r', 'username' => 'u', 'password' => 'p', 'read_only' => true]);

        $this->assertInstanceOf(ReadOnlyTransport::class, $this->transportOf($c));
        $this->assertCount(1, $c->ppp()->secrets()->list());

        foreach ([
            fn () => $c->ppp()->secrets()->add(['name' => 'b']),
            fn () => $c->ppp()->secrets()->disable('*1'),
            fn () => $c->ppp()->secrets()->remove('*1'),
            fn () => $c->systemIdentity()->update("x"),
            fn () => $this->transportOf($c)->post('/system/reboot'),
        ] as $write) {
            try {
                $write();
                $this->fail('expected UnsafeOperationException');
            } catch (UnsafeOperationException $e) {
                $this->assertStringContainsString('read-only', $e->getMessage());
            }
        }

        Http::assertSentCount(1);
    }

    public function test_read_only_config_connection(): void
    {
        config()->set('mikrotik.connections.ro', ['host' => 'r', 'username' => 'u', 'password' => 'p', 'read_only' => 'yes']);

        $this->assertInstanceOf(ReadOnlyTransport::class, $this->transportOf(Mikrotik::connection('ro')));
    }

    public function test_auto_uses_api_when_it_answers(): void
    {
        $socket = FakeApiSocket::router(['/system/identity/print' => [['!re', '=name=core'], ['!done']]], 'u', 'p');
        $auto = new AutoTransport(
            fn () => new ApiTransport('r', 8728, 'u', 'p', socketFactory: fn () => $socket),
            fn () => throw new \LogicException('fallback must not be built'),
        );

        $this->assertSame(['name' => 'core'], $auto->get('/system/identity'));
        $this->assertInstanceOf(ApiTransport::class, $auto->chosen());
    }

    public function test_auto_falls_back_to_rest_only_when_api_is_unreachable(): void
    {
        Http::fake(['https://r/rest/ip/pool' => Http::response([['.id' => '*1', 'name' => 'pool1']])]);
        $auto = new AutoTransport(
            fn () => new ApiTransport('r', 8728, 'u', 'p', socketFactory: fn () => throw ConnectionException::unreachable('r:8728')),
            fn () => new RestTransport('r', 443, 'u', 'p'),
        );

        $this->assertSame('pool1', $auto->get('/ip/pool')[0]['name']);
        $this->assertInstanceOf(RestTransport::class, $auto->chosen());
    }

    public function test_purge_forgets_cached_connections(): void
    {
        $m = $this->app->make(ConnectionManager::class);
        $a = $m->connection();
        $m->purge();

        $this->assertNotSame($a, $m->connection());
    }
}
