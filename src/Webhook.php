<?php

declare(strict_types=1);

namespace Rampsend;

use Rampsend\Exception\WebhookVerificationException;

/**
 * Verifies webhook deliveries. Rampsend signs every delivery with the Standard Webhooks scheme:
 * `webhook-id`, `webhook-timestamp` and `webhook-signature: v1,<base64 HMAC-SHA256>` over
 * "<id>.<timestamp>.<raw body>", keyed with the endpoint's `whsec_…` secret. While a rotated
 * secret is still valid, several signatures are sent and any one may match. The same values
 * also arrive as `Rampsend-Signature: t=<timestamp>,v1=<sig>`.
 *
 *     $event = Rampsend\Webhook::verify(file_get_contents('php://input'), getallheaders(), $secret);
 */
final class Webhook
{
    public const DEFAULT_TOLERANCE = 300;
    private const SECRET_PREFIX = 'whsec_';
    private const MAX_PAYLOAD_BYTES = 5 * 1024 * 1024;

    /**
     * @param string                              $payload the raw request body, exactly as received (a parsed array is refused)
     * @param array<string, string|list<string>> $headers the request headers (any case)
     * @param string                              $secret  the endpoint's signing secret (whsec_…)
     * @param int|null                            $now     unix seconds; for tests
     *
     * @return array<mixed> the decoded event
     *
     * @throws WebhookVerificationException when anything doesn't check out
     */
    public static function verify(
        mixed $payload,
        array $headers,
        #[\SensitiveParameter] string $secret,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE,
        ?int $now = null,
    ): array {
        if (!is_string($payload)) {
            // A parsed body can't be verified: re-encoding changes the bytes that were signed.
            throw new WebhookVerificationException('Pass the raw request body as a string, not a parsed value.');
        }
        if ($toleranceSeconds < 1) {
            throw new WebhookVerificationException('The tolerance must be at least one second.');
        }
        if (strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            throw new WebhookVerificationException('The webhook payload is too large.');
        }
        $key = self::secretKey($secret);

        $id = self::header($headers, 'webhook-id');
        if ($id === null || $id === '' || strlen($id) > 256 || preg_match('/^[\x21-\x7e]+$/', $id) !== 1) {
            throw new WebhookVerificationException('Missing or invalid webhook-id header.');
        }

        $timestamp = self::header($headers, 'webhook-timestamp');
        $signatures = [];
        $sigHeader = self::header($headers, 'webhook-signature');
        if ($sigHeader !== null) {
            foreach (preg_split('/\s+/', trim($sigHeader)) ?: [] as $part) {
                $pieces = explode(',', $part, 2);
                if (count($pieces) === 2 && $pieces[0] === 'v1' && $pieces[1] !== '') {
                    $signatures[] = $pieces[1];
                }
            }
        }
        $rsHeader = self::header($headers, 'rampsend-signature');
        if ($rsHeader !== null) {
            $rsTimestamp = null;
            foreach (explode(',', $rsHeader) as $part) {
                $pieces = explode('=', trim($part), 2);
                if (count($pieces) !== 2) {
                    continue;
                }
                if ($pieces[0] === 't') {
                    $rsTimestamp = $pieces[1];
                } elseif ($pieces[0] === 'v1' && $pieces[1] !== '') {
                    $signatures[] = $pieces[1];
                }
            }
            if ($rsTimestamp !== null) {
                if ($timestamp !== null && $timestamp !== $rsTimestamp) {
                    throw new WebhookVerificationException('The signature headers disagree.');
                }
                $timestamp = $rsTimestamp;
            }
        }
        if ($signatures === []) {
            throw new WebhookVerificationException('Missing webhook signature header.');
        }
        if ($timestamp === null || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            throw new WebhookVerificationException('Missing or invalid webhook timestamp.');
        }
        $ts = (int) $timestamp;
        $now ??= time();
        if (abs($now - $ts) > $toleranceSeconds) {
            throw new WebhookVerificationException('The webhook timestamp is outside the allowed tolerance.');
        }

        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $ts . '.' . $payload, $key, true));
        $ok = false;
        foreach (array_slice($signatures, 0, 10) as $candidate) {
            // Compare every candidate (no early exit) in constant time.
            $ok = hash_equals($expected, $candidate) || $ok;
        }
        if (!$ok) {
            throw new WebhookVerificationException('No signature matched.');
        }

        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new WebhookVerificationException('The webhook payload is not valid JSON.');
        }
        if (!is_array($event)) {
            throw new WebhookVerificationException('The webhook payload is not a JSON object.');
        }

        return $event;
    }

    /**
     * Signs a payload the way Rampsend does. For tests of your own webhook handler.
     *
     * @return array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}
     */
    public static function sign(string $payload, #[\SensitiveParameter] string $secret, string $id, ?int $timestamp = null): array
    {
        $timestamp ??= time();
        $sig = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $payload, self::secretKey($secret), true));

        return ['webhook-id' => $id, 'webhook-timestamp' => (string) $timestamp, 'webhook-signature' => 'v1,' . $sig];
    }

    private static function secretKey(#[\SensitiveParameter] string $secret): string
    {
        $raw = str_starts_with($secret, self::SECRET_PREFIX) ? substr($secret, strlen(self::SECRET_PREFIX)) : $secret;
        $key = base64_decode($raw, true);
        if ($key === false || strlen($key) < 16) {
            throw new WebhookVerificationException('The webhook secret is not a valid whsec_ secret.');
        }

        return $key;
    }

    /** @param array<string, string|list<string>> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $k => $v) {
            if (is_string($k) && strcasecmp(str_replace('_', '-', $k), $name) === 0) {
                if (is_array($v)) {
                    $v = $v === [] ? null : (string) reset($v);
                }

                return $v === null ? null : trim((string) $v);
            }
        }

        return null;
    }
}
