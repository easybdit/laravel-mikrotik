<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Facades;

use Easybdit\LaravelMikrotik\Connection\RouterConnection;
use Easybdit\LaravelMikrotik\Testing\FakeTransport;
use Illuminate\Support\Facades\Facade;

/**
 * @method static RouterConnection connection(?string $name = null)
 * @method static RouterConnection connect(array $config, string $name = 'runtime')
 * @method static void purge(?string $name = null)
 *
 * @see \Easybdit\LaravelMikrotik\Connection\ConnectionManager
 */
class Mikrotik extends Facade
{
    /**
     * Swaps every connection for an in-memory fake router and returns
     * it, for your own tests. See Testing\FakeTransport.
     *
     * @param array<string, array> $menus
     */
    public static function fake(array $menus = []): FakeTransport
    {
        $fake = new FakeTransport($menus);
        static::getFacadeRoot()->useTransport(fn () => $fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return 'mikrotik';
    }
}
