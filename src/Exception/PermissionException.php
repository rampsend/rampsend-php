<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/** The key's scopes, the member's role or the workspace's state don't allow this (403). */
class PermissionException extends ApiException
{
}
