<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/** Base class of every exception this library throws. */
class RampsendException extends \RuntimeException
{
    /**
     * A stable, machine-readable code: the API's error code (e.g. `validation_error`), or
     * `network_error` / `timeout` / `invalid_response` for failures on this side. Null when
     * there is none (e.g. a programmer error).
     */
    public function getErrorCode(): ?string
    {
        return null;
    }
}
