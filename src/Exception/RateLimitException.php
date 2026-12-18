<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/**
 * Too many requests (429). Short-term rate limits (`rate_limited`, `recipient_rate_limited`)
 * are retried automatically; quota limits (daily, plan, trial…) are not: wait for the reset
 * or change the plan instead of retrying.
 */
final class RateLimitException extends ApiException
{
    /** Codes that mean "slow down" rather than "you are out of quota". */
    public const TRANSIENT_CODES = ['rate_limited', 'recipient_rate_limited'];

    /** True when a quota is used up (retrying won't help until it resets). */
    public function quotaExceeded(): bool
    {
        return !in_array($this->getErrorCode(), self::TRANSIENT_CODES, true);
    }
}
