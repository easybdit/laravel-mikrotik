<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Support\AttributeValidator;

/** RADIUS client entries (/radius) and incoming CoA settings (/radius/incoming). */
final class RadiusResource
{
    public function __construct(private readonly Transport $transport)
    {
    }

    /** RADIUS servers this router asks. The "secret" field is hidden unless ->withSecrets(). */
    public function servers(): RecordMenu
    {
        return new RecordMenu($this->transport, '/radius', 'RADIUS server', ['address', 'service']);
    }

    /** @return array<string, mixed> e.g. ['accept' => 'true', 'port' => '3799'] */
    public function incoming(): array
    {
        $raw = $this->transport->get('/radius/incoming');

        return array_is_list($raw) ? ($raw[0] ?? []) : $raw;
    }

    /** @param array<string, scalar> $attributes e.g. ['accept' => true, 'port' => 3799] */
    public function updateIncoming(array $attributes): array
    {
        AttributeValidator::assertSafe($attributes, 'RADIUS incoming');
        foreach ($attributes as $k => $v) {
            if (is_bool($v)) {
                $attributes[$k] = $v ? 'true' : 'false';
            }
        }

        $this->transport->postWrite('/radius/incoming/set', $attributes);

        return $this->incoming();
    }
}
