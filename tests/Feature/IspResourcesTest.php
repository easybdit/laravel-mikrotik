<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Tests\Feature;

use Easybdit\LaravelMikrotik\Exceptions\InvalidMenuPathException;
use Easybdit\LaravelMikrotik\Exceptions\InvalidQueryException;
use Easybdit\LaravelMikrotik\Exceptions\InvalidResourceException;
use Easybdit\LaravelMikrotik\Exceptions\UnsafeOperationException;
use Easybdit\LaravelMikrotik\Facades\Mikrotik;
use Easybdit\LaravelMikrotik\Tests\TestCase;

final class IspResourcesTest extends TestCase
{
    public function test_ppp_active_lists_checks_and_kicks_sessions(): void
    {
        $fake = Mikrotik::fake(['/ppp/active' => [
            ['name' => 'alice', 'address' => '10.0.0.2', 'service' => 'pppoe'],
            ['name' => 'bob', 'address' => '10.0.0.3', 'service' => 'pppoe'],
        ]]);
        $active = Mikrotik::connection()->ppp()->active();

        $this->assertSame(2, $active->count());
        $this->assertTrue($active->isOnline('alice'));
        $this->assertSame('10.0.0.3', $active->find('bob')['address']);
        $this->assertSame(1, $active->kick('alice'));
        $this->assertSame(0, $active->kick('nobody'));
        $this->assertFalse($active->isOnline('alice'));
        $fake->assertSent('delete', '/ppp/active/*1');
    }

    public function test_ppp_profiles_upsert_is_idempotent(): void
    {
        $fake = Mikrotik::fake(['/ppp/profile' => [['name' => 'default']]]);
        $profiles = Mikrotik::connection()->ppp()->profiles();

        $first = $profiles->upsert(['name' => '10M'], ['rate-limit' => '10M/10M']);
        $second = $profiles->upsert(['name' => '10M'], ['rate-limit' => '20M/20M']);

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame('20M/20M', $profiles->first(['name' => '10M'])['rate-limit']);
        $this->assertCount(2, $fake->rows('/ppp/profile'));
    }

    public function test_ppp_secret_upsert_by_name(): void
    {
        $fake = Mikrotik::fake(['/ppp/secret' => [['name' => 'alice', 'profile' => '5M', 'password' => 'x']]]);
        $secrets = Mikrotik::connection()->ppp()->secrets();

        $this->assertSame('10M', $secrets->upsertByName('alice', ['profile' => '10M'])->profile);
        $this->assertSame('bob', $secrets->upsertByName('bob', ['password' => 'p', 'profile' => '5M'])->name);
        $this->assertNull($secrets->findByName('carol'));
        $fake->assertSent('patch', '/ppp/secret/*1', fn ($b) => $b === ['profile' => '10M']);
        $fake->assertSent('put', '/ppp/secret', fn ($b) => $b['name'] === 'bob');
    }

    public function test_simple_queue_upsert_by_name(): void
    {
        Mikrotik::fake(['/queue/simple' => []]);
        $q = Mikrotik::connection()->queue()->simple();

        $q->upsertByName('alice', ['target' => '10.0.0.2/32', 'max-limit' => '5M/5M']);
        $q->upsertByName('alice', ['max-limit' => '10M/10M']);

        $this->assertSame('10M/10M', $q->findByName('alice')->maxLimit);
    }

    public function test_hotspot_users_active_and_bindings(): void
    {
        $fake = Mikrotik::fake([
            '/ip/hotspot/user'   => [['name' => 'guest1', 'password' => 'pw', 'profile' => 'default']],
            '/ip/hotspot/active' => [['user' => 'guest1', 'address' => '172.16.0.5']],
        ]);
        $hs = Mikrotik::connection()->hotspot();

        $this->assertArrayNotHasKey('password', $hs->users()->first(['name' => 'guest1']));
        $this->assertSame('pw', $hs->users()->withSecrets()->first(['name' => 'guest1'])['password']);
        $this->assertSame(1, $hs->active()->kick('guest1'));
        $hs->ipBindings()->add(['mac-address' => 'AA:BB:CC:DD:EE:FF', 'type' => 'bypassed']);
        $hs->users()->disable('guest1');

        $this->assertSame('true', $fake->rows('/ip/hotspot/user')[0]['disabled']);
        $fake->assertSent('put', '/ip/hotspot/ip-binding');
    }

    public function test_filters_on_secret_fields_need_with_secrets(): void
    {
        Mikrotik::fake(['/ip/hotspot/user' => []]);

        $this->expectException(InvalidQueryException::class);
        Mikrotik::connection()->hotspot()->users()->list(['password' => 'x']);
    }

    public function test_address_list_add_is_idempotent_and_remove_by_address(): void
    {
        $fake = Mikrotik::fake(['/ip/firewall/address-list' => []]);
        $al = Mikrotik::connection()->firewall()->addressLists();

        $al->add('expired', '10.0.0.9', comment: 'unpaid', timeout: '1d');
        $al->add('expired', '10.0.0.9');

        $this->assertTrue($al->contains('expired', '10.0.0.9'));
        $this->assertCount(1, $al->entries('expired'));
        $this->assertSame(1, $al->removeAddress('expired', '10.0.0.9'));
        $this->assertFalse($al->contains('expired', '10.0.0.9'));
        $fake->assertSent('put', '/ip/firewall/address-list', fn ($b) => $b === ['list' => 'expired', 'address' => '10.0.0.9', 'comment' => 'unpaid', 'timeout' => '1d']);
    }

    public function test_nat_needs_a_chain_and_remove_where_needs_a_filter(): void
    {
        Mikrotik::fake(['/ip/firewall/nat' => [['chain' => 'srcnat', 'action' => 'masquerade']]]);
        $nat = Mikrotik::connection()->firewall()->nat();

        try {
            $nat->add(['action' => 'masquerade']);
            $this->fail('expected InvalidResourceException');
        } catch (InvalidResourceException) {
        }

        $this->expectException(UnsafeOperationException::class);
        $nat->removeWhere([]);
    }

    public function test_read_only_menus_refuse_writes(): void
    {
        Mikrotik::fake(['/ip/neighbor' => [['address' => '10.0.0.1']]]);

        $this->assertCount(1, Mikrotik::connection()->ip()->neighbors()->list());
        $this->expectException(InvalidResourceException::class);
        Mikrotik::connection()->ip()->neighbors()->remove('*1');
    }

    public function test_bad_identifier_and_bad_attribute_are_refused(): void
    {
        Mikrotik::fake(['/ip/arp' => []]);
        $arp = Mikrotik::connection()->ip()->arp();

        try {
            $arp->find('../x');
            $this->fail('expected InvalidMenuPathException');
        } catch (InvalidMenuPathException) {
        }

        $this->expectException(InvalidResourceException::class);
        $arp->add(['address' => '1.1.1.1', 'interface' => 'ether1', '.id' => '*1']);
    }

    public function test_radius_servers_and_incoming(): void
    {
        $fake = Mikrotik::fake([
            '/radius'          => [['address' => '10.9.9.9', 'service' => 'ppp,hotspot', 'secret' => 's3']],
            '/radius/incoming' => ['accept' => 'false', 'port' => '3799'],
        ]);
        $radius = Mikrotik::connection()->radius();

        $this->assertArrayNotHasKey('secret', $radius->servers()->list()->first());
        $this->assertSame('true', $radius->updateIncoming(['accept' => true])['accept']);
        $fake->assertSent('postWrite', '/radius/incoming/set', fn ($b) => $b === ['accept' => 'true']);
    }

    public function test_system_clock_version_packages_and_reboot_needs_confirm(): void
    {
        $fake = Mikrotik::fake([
            '/system/clock'    => ['time' => '10:00:00', 'time-zone-name' => 'Asia/Dhaka'],
            '/system/resource' => ['version' => '6.49.10 (long-term)'],
            '/system/package'  => [['name' => 'routeros', 'version' => '6.49.10']],
        ]);
        $sys = Mikrotik::connection()->system();

        $this->assertSame('Asia/Dhaka', $sys->clock()['time-zone-name']);
        $this->assertSame('6.49.10', $sys->version());
        $this->assertSame(6, $sys->majorVersion());
        $this->assertSame('routeros', $sys->packages()->first()['name']);

        try {
            $sys->reboot();
            $this->fail('expected UnsafeOperationException');
        } catch (UnsafeOperationException) {
        }
        $fake->assertNothingWritten();

        $sys->reboot(confirm: true);
        $fake->assertSent('postWrite', '/system/reboot');
    }

    public function test_ping_summary(): void
    {
        $fake = Mikrotik::fake();
        $fake->command('/ping', [
            ['seq' => '0', 'host' => '8.8.8.8', 'time' => '12ms', 'sent' => '1', 'received' => '1', 'packet-loss' => '0'],
            ['seq' => '1', 'host' => '8.8.8.8', 'status' => 'timeout', 'sent' => '2', 'received' => '1', 'packet-loss' => '50', 'avg-rtt' => '12ms'],
        ]);

        $r = Mikrotik::connection()->tools()->ping('8.8.8.8', count: 2);

        $this->assertSame(2, $r['sent']);
        $this->assertSame(1, $r['received']);
        $this->assertSame(50, $r['loss']);
        $this->assertSame('12ms', $r['avg_rtt']);
        $fake->assertSent('post', '/ping', fn ($b) => $b === ['address' => '8.8.8.8', 'count' => '2']);

        $this->expectException(InvalidResourceException::class);
        Mikrotik::connection()->tools()->ping('8.8.8.8', count: 1000);
    }

    public function test_record_menu_for_any_path_validates_the_path(): void
    {
        Mikrotik::fake(['/interface/vlan' => [['name' => 'vlan10', 'vlan-id' => '10']]]);

        $this->assertSame('10', Mikrotik::connection()->record('/interface/vlan')->first(['name' => 'vlan10'])['vlan-id']);

        $this->expectException(InvalidMenuPathException::class);
        Mikrotik::connection()->record('/interface/../user');
    }

    public function test_streaming_helpers_on_a_streaming_transport(): void
    {
        $fake = Mikrotik::fake();
        $fake->stream('/log/print', [
            ['topics' => 'pppoe,info', 'message' => 'alice logged in'],
            ['topics' => 'system,info', 'message' => 'config changed'],
            ['topics' => 'pppoe,info', 'message' => 'bob logged in'],
        ]);
        $fake->stream('/interface/monitor-traffic', [['name' => 'ether1', 'rx-bits-per-second' => '1000', 'tx-bits-per-second' => '2000']]);

        $c = Mikrotik::connection();
        $lines = [];
        $c->watchLogs(function (array $row) use (&$lines) {
            $lines[] = $row['message'];
        }, seconds: 5, topic: 'pppoe');

        $rates = [];
        $c->watchTraffic('ether1', function ($rate) use (&$rates) {
            $rates[] = $rate;

            return false;
        });

        $this->assertTrue($c->canStream());
        $this->assertSame(['alice logged in', 'bob logged in'], $lines);
        $this->assertCount(1, $rates);
        $fake->assertSent('listen', '/log/print', fn ($a) => $a === ['follow-only' => '']);
    }

    public function test_rest_connections_say_they_cannot_stream(): void
    {
        $c = Mikrotik::connection();

        $this->assertFalse($c->canStream());
        $this->expectException(\LogicException::class);
        $c->tools()->torch('ether1');
    }

    public function test_fake_assertions(): void
    {
        $fake = Mikrotik::fake(['/ip/pool' => [['name' => 'p1', 'ranges' => '10.0.0.2-10.0.0.254']]]);

        Mikrotik::connection()->ip()->pools()->list();

        $fake->assertSent('get', '/ip/pool');
        $fake->assertNotSent('put', '/ip/pool');
        $fake->assertNothingWritten();
        $fake->assertSentCount(1);
    }
}
