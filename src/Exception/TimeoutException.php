<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/** The request took longer than the configured timeout. */
class TimeoutException extends ConnectionException
{
    public function getErrorCode(): ?string
    {
        return 'timeout';
    }
}
