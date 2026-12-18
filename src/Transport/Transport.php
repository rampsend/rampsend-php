<?php

declare(strict_types=1);

namespace Rampsend\Transport;

use Rampsend\Exception\ConnectionException;
use Rampsend\Exception\TimeoutException;

/**
 * Sends one HTTP request. Implementations must not follow redirects, must verify TLS, and
 * must throw ConnectionException (TimeoutException for timeouts) when no response arrives.
 * Swap it in tests or to route through your own HTTP stack.
 */
interface Transport
{
    /**
     * @throws ConnectionException
     * @throws TimeoutException
     */
    public function send(#[\SensitiveParameter] Request $request): Response;
}
