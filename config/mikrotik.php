<?php

// config for easybdit/laravel-mikrotik

return [

    /*
    |--------------------------------------------------------------------------
    | Default Connection
    |--------------------------------------------------------------------------
    |
    | The named connection (see "connections" below) used when a connection
    | name is not explicitly requested, e.g. Mikrotik::connection() without
    | an argument.
    |
    */

    'default' => env('MIKROTIK_CONNECTION', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Connections
    |--------------------------------------------------------------------------
    |
    | Each entry describes one MikroTik router. Add one entry per router,
    | e.g. "office-main", "branch-01". Routers kept in your database do not
    | need an entry: pass the same keys to Mikrotik::connect([...]).
    |
    | transport:
    |   'rest' - HTTPS REST API, RouterOS >= v7.1beta4, www-ssl service on.
    |   'api'  - API service, RouterOS v6 and v7: port 8728, or 8729 with
    |            'tls' => true (api-ssl). Needed for live streaming.
    |   'auto' - API first; REST ('rest_port', default 443) only if the API
    |            port cannot be reached.
    |
    | read_only => true refuses every write (add/set/remove, reboot, ...)
    | before it is sent; reads, ping, torch and streaming still work.
    |
    | verify_tls should stay true in production. Only disable it for a
    | router using a self-signed certificate you have not imported into
    | a trusted CA store, and only if you understand the risk.
    |
    | retry (P9, opt-in) is 0 attempts by default — identical to every
    | version of this package before P9. Set 'times' above 0 to retry a
    | request; only a transient connection failure or a RouterOS-side 5xx
    | response is retried, never an authentication rejection or any other
    | 4xx. 'sleep' is the delay between attempts, in milliseconds.
    |
    */

    'connections' => [

        'default' => [
            'transport'   => env('MIKROTIK_TRANSPORT', 'rest'),
            'host'        => env('MIKROTIK_HOST'),
            // Empty = 443 for rest, 8728 for api (8729 with tls).
            'port'        => env('MIKROTIK_PORT'),
            'username'    => env('MIKROTIK_USERNAME', 'admin'),
            'password'    => env('MIKROTIK_PASSWORD', ''),
            'verify_tls'  => env('MIKROTIK_VERIFY_TLS', true),
            'timeout'     => env('MIKROTIK_TIMEOUT', 10),
            'tls'         => env('MIKROTIK_API_TLS', false),
            'read_only'   => env('MIKROTIK_READ_ONLY', false),
            'retry' => [
                'times' => env('MIKROTIK_RETRY_TIMES', 0),
                'sleep' => env('MIKROTIK_RETRY_SLEEP', 0),
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | Optional delivery of P5 alert (triggered/resolved) notifications via
    | Monitoring\AlertNotifier. Both channels are disabled by default: an
    | application that sets neither *_ENABLED variable is unaffected, and
    | AlertNotifier::notify() is a silent no-op with nothing configured.
    |
    | 'mail.to' accepts a single address or a comma-separated list.
    |
    */

    'notifications' => [

        'mail' => [
            'enabled' => env('MIKROTIK_NOTIFY_MAIL_ENABLED', false),
            'to'      => env('MIKROTIK_NOTIFY_MAIL_TO'),
        ],

        'webhook' => [
            'enabled' => env('MIKROTIK_NOTIFY_WEBHOOK_ENABLED', false),
            'url'     => env('MIKROTIK_NOTIFY_WEBHOOK_URL'),
        ],

    ],

];
