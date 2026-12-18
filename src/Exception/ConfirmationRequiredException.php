<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/**
 * A two-step action needs a person's approval first (409 `confirm_required`). Nothing was done.
 * Show getSummary() to the person and, only after they agree, repeat the same call with
 * `confirm_token` set to getConfirmToken(). This library never confirms on its own.
 */
final class ConfirmationRequiredException extends ConflictException
{
    public function getConfirmToken(): ?string
    {
        $t = $this->getBody()['confirm_token'] ?? null;

        return is_string($t) ? $t : null;
    }

    /** What the action would do, in words for the person. */
    public function getSummary(): mixed
    {
        return $this->getBody()['summary'] ?? null;
    }
}
