<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/** The request was refused as invalid (400, 415 or 422). */
class ValidationException extends ApiException
{
}
