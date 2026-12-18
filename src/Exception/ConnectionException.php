<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/** The request never got an answer (DNS, TLS, connection reset, response too large…). */
class ConnectionException extends RampsendException
{
    public function getErrorCode(): ?string
    {
        return 'network_error';
    }
}
