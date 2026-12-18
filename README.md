# Rampsend PHP library

The official PHP client for the [Rampsend API](https://rampsend.com/developers): send email, manage profiles, lists, segments, automations, inboxes, webhooks and domains, and read your analytics.

- PHP 8.2 or newer (8.2 is the first version that keeps the API key out of stack traces), with the `curl` and `json` extensions; no other runtime dependencies
- Laravel: see [`rampsend/rampsend-laravel`](https://github.com/rampsend/rampsend-laravel)

## Install

```bash
composer require rampsend/rampsend-php
```

## Quick start

```php
<?php
require 'vendor/autoload.php';

$rampsend = Rampsend\Rampsend::client(); // reads RAMPSEND_API_KEY

$email = $rampsend->emails->send([
    'from' => 'Acme <hello@acme.com>',
    'to' => 'ada@example.com',
    'subject' => 'Your order has shipped',
    'html' => '<p>It is on its way.</p>',
]);

echo $email['id'];
```

## Authentication

Create an API key in Rampsend under **Developers → API keys** and keep it on your server, in an environment variable or a secrets store. `Rampsend::client()` (or `new Rampsend\Client()`) with no key reads `RAMPSEND_API_KEY`. Never ship a key to a browser or a mobile app.

```php
$rampsend = new Rampsend\Client($key, [
    'base_url' => 'https://app.rampsend.com/api/v1', // else RAMPSEND_BASE_URL, else this
    'timeout' => 30,          // seconds for the whole request (default 30)
    'connect_timeout' => 10,
    'max_retries' => 2,       // 0 to 5 (default 2)
    'headers' => ['X-Trace' => 'abc'],
]);
```

Every API operation is a method on a resource, named as in the API reference: `$rampsend->domains->list()`, `$rampsend->profiles->upsert([...])`, `$rampsend->emails->batch->send([...])`, `$rampsend->automations->runs->create($flowId, [...])`. Arguments, in order:

1. path ids, as strings (`$rampsend->emails->get($emailId)`);
2. `$params`: the JSON body for POST / PUT / PATCH (and the DELETEs that take one), otherwise the query. An operation that takes both reads its query from `$params['query']`. Field names are the API's own (`reply_to`, `scheduled_at`);
3. `$options`: `idempotency_key`, `timeout`, `max_retries`, `headers`, plus the operation's own header options (`batch_validation`, `if_match`).

Answers are decoded JSON arrays. `$rampsend->lastResponse()` gives the raw status and headers of the last call and `$rampsend->lastRequestId()` its request id.

## Sending

```php
// Scheduling and attachments
$rampsend->emails->send([
    'from' => 'Acme <hello@acme.com>',
    'to' => ['ada@example.com'],
    'subject' => 'Your invoice',
    'html' => '<p>Attached.</p>',
    'scheduled_at' => '2027-01-05T09:00:00Z',
    'attachments' => [['filename' => 'invoice.pdf', 'content' => base64_encode($pdf)]],
]);

// Up to 100 emails in one call
$rampsend->emails->batch->send([
    ['from' => 'hello@acme.com', 'to' => 'ada@example.com', 'subject' => 'Hi Ada', 'text' => 'Hello'],
    ['from' => 'hello@acme.com', 'to' => 'alan@example.com', 'subject' => 'Hi Alan', 'text' => 'Hello'],
], ['batch_validation' => 'permissive']);

// Your own idempotency key makes retries across processes safe too
$rampsend->emails->send($email, ['idempotency_key' => 'order-1042-shipped']);
```

Request bodies over 4,000,000 bytes are refused before anything is sent.

## Errors

Every failure throws a `Rampsend\Exception\RampsendException`. `getErrorCode()` gives a stable code: the API's (`validation_error`, `not_found`, …) or `network_error`, `timeout` and `invalid_response` for failures on this side. Answers from the API throw an `ApiException` subclass chosen by status, with `getStatus()`, `getMessage()`, `getRequestId()`, `getErrors()` (field problems with a JSON `pointer`), `getRetryAfter()` and the decoded problem document in `getBody()`:

| Exception | When |
| --- | --- |
| `AuthenticationException` | 401: missing, invalid or revoked key |
| `PaymentRequiredException` | 402: no allowance or credits left |
| `PermissionException` | 403: scope, role or workspace state |
| `NotFoundException` | 404 |
| `ConflictException` | 409 (`ConfirmationRequiredException` for two-step changes) |
| `ValidationException` | 400, 413 (`PayloadTooLargeException`), 415, 422 |
| `RateLimitException` | 429 (`quotaExceeded()` tells a used-up quota from a short-term limit) |
| `ServerException` | 5xx |
| `ConnectionException` / `TimeoutException` | no answer |

```php
try {
    $rampsend->emails->send($email);
} catch (Rampsend\Exception\ValidationException $e) {
    foreach ($e->getErrors() as $problem) {
        error_log($problem['pointer'] . ': ' . $problem['detail']);
    }
    error_log('request ' . $e->getRequestId());
}
```

## Retries

The library retries at most `max_retries` times (default 2, at most 5), with exponential backoff and full jitter, and only where a repeat can't do harm:

- short-term rate limits (`rate_limited`, `recipient_rate_limited`), `service_unavailable`, and an idempotent request that is still running (`idempotency_conflict`);
- other server errors, timeouts and network errors only for GET / PUT / DELETE and calls that carry an idempotency key.

Used-up quotas (daily, plan, trial and similar limits) are never retried, and neither is anything that asks to wait more than 60 seconds. A `Retry-After` the library can't read (a negative number, text, anything but seconds or an HTTP date) counts as too long, so that call is not retried either. Operations that accept an `Idempotency-Key` get a fresh random one per call, reused by that call's retries, so a retry can never act twice.

## Pagination

List methods return one page. Their `…All()` twins walk every page for you:

```php
foreach ($rampsend->emails->listAll(['status' => 'bounced']) as $email) {
    echo $email['to'], PHP_EOL;
}
```

The walk stops after 10,000 pages unless you pass a lower cap as the last argument.

## Webhooks

Verify every delivery before trusting it. Pass the raw body (not a decoded array), the request headers and the endpoint's signing secret (`whsec_…`):

```php
try {
    $event = $rampsend->webhooks->verify(file_get_contents('php://input'), getallheaders(), getenv('RAMPSEND_WEBHOOK_SECRET'));
} catch (Rampsend\Exception\WebhookVerificationException) {
    http_response_code(400);
    exit;
}
```

`Rampsend\Webhook::verify()` does the same without a client. Deliveries more than five minutes old or ahead are refused. While you rotate a secret, deliveries carry a signature for each valid secret and either one verifies. Keep the event id (`webhook-id`) to drop repeats.

## Two-step changes

Some changes ask for a person's agreement first, in one of two ways. The library never confirms on its own.

- Big actions (sending or canceling a campaign, deleting a profile or segment, publishing an automation…) answer every caller with a summary and a `confirm_token`, and change nothing. That answer is a normal result: read it with `Rampsend\Confirmation::from($result)`.
- Smaller destructive changes made through connected apps throw `ConfirmationRequiredException`, with `getSummary()` and `getConfirmToken()`.

Either way, show the summary to a person, and only after they agree repeat the same call with `confirm_token` in `$params`.

```php
$result = $client->campaigns->send($campaignId);
if ($confirmation = Rampsend\Confirmation::from($result)) {
    // show $confirmation->summary; after a yes:
    $result = $client->campaigns->send($campaignId, ['confirm_token' => $confirmation->confirmToken]);
}
```

## Every resource

See [REFERENCE.md](REFERENCE.md) for every resource and method (generated from the API document).

CSV downloads (`$client->imports->getResultsCsv()`, `$client->migrations->getIssuesCsv()`) return the text as a string. `$client->inboxes->waitForMessages()` holds the request open while it waits, so its timeout stretches to the wait asked for + 15 s unless you pass `timeout`.

## Security

- Only `https` base URLs are accepted (`http` just for `localhost`), never with credentials in them; TLS is always verified and redirects are never followed, so your key only goes to the host you configured.
- The key never appears in exception messages or dumps of the client (`var_dump`, `print_r`, `var_export`, casts), and the client refuses to be serialized or cloned.
- Path ids are percent-encoded; header values are checked for line breaks; `Authorization`, `Content-Type` and `User-Agent` can't be overridden.
- Nothing is sent anywhere but the API: no telemetry. The only identifying header is `User-Agent: rampsend-php/<version>`.
- Server-side only: never expose an API key to browsers or apps.

## Differences from the conventions

- Exceptions use PHP's `…Exception` suffix (`AuthenticationException` for `AuthenticationError`). `PaymentRequiredException` (402) and `PayloadTooLargeException` (413, a `ValidationException`) are extra classes.
- The error code is `getErrorCode()`, since PHP's `getCode()` is the HTTP status.
- Options are snake_case array keys (`idempotency_key`, `max_retries`, `batch_validation`), matching the API's field names.
- `connect_timeout` is an extra client option.

## Development

```bash
composer install
composer test            # phpunit
```

In Rampsend's main repository, `composer generate` regenerates `src/Generated` and
`REFERENCE.md` from `sdks/spec/manifest.json` (`composer generate:check` fails when they are out
of date).

`src/Generated` and `REFERENCE.md` are written by `sdks/tools/gen-php.mjs`; don't edit them by hand.

## License

MIT, see [LICENSE](LICENSE).

## About this repository

This repository is a read-only mirror. The Rampsend PHP SDK is developed in Rampsend's main
repository and copied here automatically on every change, so the code you see is exactly what
we ship. Generated folders are written from the Rampsend API description (`spec/` when present);
please don't edit them by hand.

- **Bugs and ideas:** open an issue here. We read every one.
- **Pull requests:** welcome as a way to show a fix. We port it into the main repository and
  credit you; the pull request itself is then closed, because the next sync would overwrite it.
- **Security issues:** never open a public issue. See [SECURITY.md](SECURITY.md).
