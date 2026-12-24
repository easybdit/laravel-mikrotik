<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Support\ResponseNormalizer;

/**
 * Namespace object for RouterOS's `/ppp/*` menus (P17). Implements
 * secrets() only (`/ppp/secret`) — PPP profiles/active-connections are
 * not implemented.
 */
final class PppResource
{
    public function __construct(
        private readonly Transport $transport,
        private readonly ResponseNormalizer $normalizer,
    ) {
    }

    public function secrets(): PppSecretResource
    {
        return new PppSecretResource($this->transport, $this->normalizer);
    }

    /** Online sessions (/ppp/active): list, isOnline(), kick(). */
    public function active(): PppActiveResource
    {
        return new PppActiveResource($this->transport);
    }

    /** PPP profiles (/ppp/profile), e.g. rate-limit, local/remote address. */
    public function profiles(): RecordMenu
    {
        return new RecordMenu($this->transport, '/ppp/profile', 'PPP profile', ['name'], toggle: false);
    }
}
