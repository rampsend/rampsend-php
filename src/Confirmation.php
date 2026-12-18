<?php

declare(strict_types=1);

namespace Rampsend;

/**
 * The API asking a person to agree before a big change (send a campaign, delete a profile,
 * publish an automation…). Nothing has changed yet: show the summary to the person, and only
 * after they agree repeat the same call with `confirm_token` in its params. The SDK never
 * confirms on its own.
 */
final class Confirmation
{
    /**
     * @param list<string>          $summary
     * @param array<string, int>    $counts
     * @param list<string>          $warnings
     * @param array<string, mixed>  $raw      the whole answer
     */
    private function __construct(
        public readonly string $confirmToken,
        public readonly array $summary,
        public readonly ?string $expiresAt,
        public readonly ?string $actionRequired,
        public readonly array $counts,
        public readonly array $warnings,
        public readonly array $raw,
    ) {
    }

    /**
     * The confirmation request in a two-step result, or null when the result is the change itself.
     *
     * @param array<mixed>|string $result what a resource method returned
     */
    public static function from(array|string $result): ?self
    {
        if (!is_array($result) || !isset($result['confirm_token']) || !is_string($result['confirm_token']) || $result['confirm_token'] === '') {
            return null;
        }
        if (($result['confirmed'] ?? false) === true) {
            return null;
        }
        $strings = static fn (mixed $v): array => is_array($v) ? array_values(array_filter($v, 'is_string')) : [];

        return new self(
            $result['confirm_token'],
            $strings($result['summary'] ?? null),
            is_string($result['expires_at'] ?? null) ? $result['expires_at'] : null,
            is_string($result['action_required'] ?? null) ? $result['action_required'] : null,
            is_array($result['counts'] ?? null) ? array_filter($result['counts'], 'is_int') : [],
            $strings($result['warnings'] ?? null),
            $result,
        );
    }

    /** Whether a two-step result is only a confirmation request (nothing changed). */
    public static function required(array|string $result): bool
    {
        return self::from($result) !== null;
    }
}
