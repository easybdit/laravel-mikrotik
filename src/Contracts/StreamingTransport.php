<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Contracts;

/**
 * A transport that can run a long-running RouterOS command and hand
 * back each row as it arrives (e.g. "/log/print follow",
 * "/interface/monitor-traffic", "/ping", "/tool/torch").
 *
 * Only the API transport can do this: RouterOS's REST API has no
 * streaming (help.mikrotik.com "REST API").
 */
interface StreamingTransport
{
    /**
     * Runs $command with $arguments and calls $onRow(array $row) for
     * every row. Stops when $onRow returns false, when $maxSeconds have
     * passed, or when the command ends by itself. The command is
     * cancelled on the router before this returns.
     *
     * @param array<string, scalar> $arguments
     * @param callable(array<string, string>): (bool|void) $onRow
     * @return int Number of rows delivered.
     */
    public function listen(string $command, array $arguments, callable $onRow, int $maxSeconds = 30): int;
}
