<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/** The request body is too large (413). A ValidationException, as in the shared conventions. */
class PayloadTooLargeException extends ValidationException
{
}
