<?php

declare(strict_types=1);

namespace Rampsend;

use Rampsend\Exception\ApiException;
use Rampsend\Exception\AuthenticationException;
use Rampsend\Exception\ConfirmationRequiredException;
use Rampsend\Exception\ConflictException;
use Rampsend\Exception\ConnectionException;
use Rampsend\Exception\InvalidArgumentException;
use Rampsend\Exception\NotFoundException;
use Rampsend\Exception\PayloadTooLargeException;
use Rampsend\Exception\PaymentRequiredException;
use Rampsend\Exception\PermissionException;
use Rampsend\Exception\RateLimitException;
use Rampsend\Exception\ServerException;
use Rampsend\Exception\ValidationException;
use Rampsend\Generated\BaseClient;
use Rampsend\Transport\CurlTransport;
use Rampsend\Transport\Request;
use Rampsend\Transport\Response;
use Rampsend\Transport\Transport;

/**
 * The Rampsend API client.
 *
 *     $rampsend = new Rampsend\Client('rs_live_…');
 *     $email = $rampsend->emails->send([...]);
 *
 * Options: base_url (else RAMPSEND_BASE_URL, else the public API), timeout (seconds, default 30),
 * connect_timeout (default 10), max_retries (0–5, default 2), headers (extra headers on every
 * request; Authorization, Content-Type and User-Agent can't be overridden), transport.
 */
final class Client extends BaseClient
{
    public const VERSION = '0.1.0';
    /** The API version this library was generated from. */
    public const API_VERSION = \Rampsend\Generated\OperationMap::API_VERSION;
    public const DEFAULT_BASE_URL = 'https://app.rampsend.com/api/v1';
    public const DEFAULT_TIMEOUT = 30;

    /** The API refuses bodies above this many bytes; larger ones fail here, before sending. */
    public const MAX_BODY_BYTES = 4_000_000;

    /** Retry-After values above this (seconds) are not waited for: the error is thrown. */
    public const MAX_RETRY_AFTER = 60;

    /** Seconds added to a long poll's wait so its answer has time to arrive. */
    private const LONG_POLL_SLACK = 15;

    private const OPTION_KEYS = ['base_url', 'timeout', 'connect_timeout', 'max_retries', 'headers', 'transport', 'sleeper'];
    private const RESERVED_HEADERS = [
        'authorization', 'proxy-authorization', 'host', 'content-length', 'transfer-encoding',
        'connection', 'cookie', 'idempotency-key', 'content-type', 'user-agent', 'accept',
    ];
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];
    private const RETRY_BASE = 0.5;
    private const RETRY_CAP = 8.0;

    /**
     * API keys live outside the client objects, so no dump of a client (var_dump, print_r,
     * var_export, an (array) cast, a debugger's object view) can show one.
     *
     * @var \WeakMap<self, string>|null
     */
    private static ?\WeakMap $apiKeys = null;
    private readonly string $baseUrl;
    private readonly float $timeout;
    private readonly float $connectTimeout;
    private readonly int $maxRetries;
    /** @var array<string, string> */
    private readonly array $defaultHeaders;
    private readonly Transport $transport;
    /** @var callable(float): void */
    private $sleeper;
    private ?Response $lastResponse = null;

    /**
     * @param string|null          $apiKey  an API key; falls back to the RAMPSEND_API_KEY environment variable
     * @param array<string, mixed> $options see the class comment
     */
    public function __construct(#[\SensitiveParameter] ?string $apiKey = null, array $options = [])
    {
        foreach (array_keys($options) as $k) {
            if (!in_array($k, self::OPTION_KEYS, true)) {
                throw new InvalidArgumentException(sprintf('Unknown client option "%s".', (string) $k));
            }
        }

        if ($apiKey === null) {
            $env = getenv('RAMPSEND_API_KEY');
            $apiKey = is_string($env) ? $env : null;
        }
        if ($apiKey === null || $apiKey === '') {
            throw new InvalidArgumentException('No API key: pass one to the client or set RAMPSEND_API_KEY.');
        }
        // Printable ASCII only, so the key can never inject a header line.
        if (strlen($apiKey) > 512 || preg_match('/^[\x21-\x7e]+$/', $apiKey) !== 1) {
            throw new InvalidArgumentException('The API key has an invalid format (it must be one line of printable characters).');
        }
        self::$apiKeys ??= new \WeakMap();
        self::$apiKeys[$this] = $apiKey;

        $baseUrl = $options['base_url'] ?? null;
        if ($baseUrl === null) {
            $env = getenv('RAMPSEND_BASE_URL');
            $baseUrl = is_string($env) && $env !== '' ? $env : self::DEFAULT_BASE_URL;
        }
        $this->baseUrl = self::checkBaseUrl((string) $baseUrl);
        $this->timeout = self::positiveFloat($options['timeout'] ?? self::DEFAULT_TIMEOUT, 'timeout');
        $this->connectTimeout = self::positiveFloat($options['connect_timeout'] ?? 10, 'connect_timeout');

        $this->maxRetries = self::checkRetries($options['max_retries'] ?? 2);

        $this->defaultHeaders = self::checkHeaders($options['headers'] ?? []);

        $transport = $options['transport'] ?? null;
        if ($transport !== null && !$transport instanceof Transport) {
            throw new InvalidArgumentException('transport must implement Rampsend\Transport\Transport.');
        }
        $this->transport = $transport ?? new CurlTransport();

        $sleeper = $options['sleeper'] ?? null;
        if ($sleeper !== null && !is_callable($sleeper)) {
            throw new InvalidArgumentException('sleeper must be callable.');
        }
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int) round($seconds * 1_000_000));
            }
        };

        $this->initResources($this);
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /** The raw response of the last request (status, headers, body), or null before the first one. */
    public function lastResponse(): ?Response
    {
        return $this->lastResponse;
    }

    /** X-Request-Id of the last response: quote it when contacting support. */
    public function lastRequestId(): ?string
    {
        return $this->lastResponse?->header('x-request-id');
    }

    /**
     * Calls one API operation. Used by the generated resources; prefer those.
     *
     * @internal
     *
     * @param array<string, string|int>  $pathParams
     * @param array<string, mixed>|null  $query
     * @param array<mixed>|null          $body
     * @param array<string, mixed>       $options    idempotency_key, headers, timeout, max_retries, + the op's header options
     * @param array{operation: string, idempotency: bool, retry_safe: bool, body_kind?: string, deep_object?: list<string>, header_options?: array<string, string>, text?: bool, long_poll?: array{param: string, default: int, max: int}} $op
     *
     * @return array<mixed>|string a string for text (CSV) operations
     */
    public function request(string $method, string $pathTemplate, array $pathParams, ?array $query, ?array $body, array $options, array $op): array|string
    {
        $headerOptions = $op['header_options'] ?? [];
        $headers = $this->defaultHeaders;
        foreach ($options as $k => $v) {
            if ($k === 'idempotency_key' || $k === 'timeout' || $k === 'max_retries') {
                continue;
            }
            if ($k === 'headers') {
                $headers = array_merge($headers, self::checkHeaders($v));
                continue;
            }
            if (isset($headerOptions[$k])) {
                if ($v !== null) {
                    $headers = array_merge($headers, self::checkHeaders([$headerOptions[$k] => is_scalar($v) ? (string) $v : $v]));
                }
                continue;
            }
            throw new InvalidArgumentException(sprintf('Unknown option "%s" for %s.', (string) $k, $op['operation']));
        }

        if (isset($options['timeout'])) {
            $timeout = self::positiveFloat($options['timeout'], 'timeout');
        } elseif (isset($op['long_poll'])) {
            // A long poll holds the request open while it waits: allow the wait asked for + 15 s.
            $timeout = self::longPollTimeout($op['long_poll'], $query ?? []);
        } else {
            $timeout = $this->timeout;
        }
        $maxRetries = isset($options['max_retries']) ? self::checkRetries($options['max_retries']) : $this->maxRetries;

        $idempotencyKey = null;
        if (array_key_exists('idempotency_key', $options) && $options['idempotency_key'] !== null) {
            if (!$op['idempotency']) {
                throw new InvalidArgumentException(sprintf('%s does not take an idempotency key.', $op['operation']));
            }
            $idempotencyKey = self::checkIdempotencyKey($options['idempotency_key']);
        } elseif ($op['idempotency']) {
            // One key per logical call, reused by every retry, so a retry can never act twice.
            $idempotencyKey = self::uuid4();
        }
        $retrySafe = $op['retry_safe'] || $idempotencyKey !== null;

        $url = $this->baseUrl . self::buildPath($pathTemplate, $pathParams) . self::buildQuery($query ?? [], $op['deep_object'] ?? []);

        $headers['Authorization'] = 'Bearer ' . self::$apiKeys[$this];
        $headers['Accept'] = !empty($op['text']) ? 'text/csv, application/json;q=0.5' : 'application/json';
        $headers['User-Agent'] = 'rampsend-php/' . self::VERSION;
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = self::encodeJson($body, $op['body_kind'] ?? 'object');
            if (strlen($payload) > self::MAX_BODY_BYTES) {
                throw new InvalidArgumentException(sprintf('The request body is %d bytes; the API accepts at most %d.', strlen($payload), self::MAX_BODY_BYTES));
            }
        }

        $request = new Request($method, $url, $headers, $payload, $timeout, min($this->connectTimeout, $timeout));

        $attempt = 0;
        while (true) {
            try {
                $response = $this->transport->send($request);
            } catch (ConnectionException $e) {
                if ($retrySafe && $attempt < $maxRetries) {
                    ($this->sleeper)($this->backoff($attempt, null));
                    $attempt++;
                    continue;
                }
                throw $e;
            }
            $this->lastResponse = $response;

            if ($response->status >= 200 && $response->status < 300) {
                return !empty($op['text']) ? $response->body : self::decodeSuccess($response);
            }

            $error = self::toException($response);
            if ($attempt < $maxRetries && self::shouldRetry($error, $retrySafe)) {
                ($this->sleeper)($this->backoff($attempt, $error->getRetryAfter()));
                $attempt++;
                continue;
            }
            throw $error;
        }
    }

    /**
     * Whether an error answer may be retried. Only short-term conditions are: per-minute rate
     * limits, a temporarily unavailable service and an idempotent request still running; other
     * server errors only when repeating the request can't act twice. Quotas never are.
     *
     * @internal
     */
    public static function shouldRetry(ApiException $e, bool $retrySafe): bool
    {
        $retryAfter = $e->getRetryAfter();
        if ($retryAfter !== null && $retryAfter > self::MAX_RETRY_AFTER) {
            return false;
        }
        // A Retry-After that is present but can't be read counts as too long (abuse control).
        $raw = $e->getHeaders()['retry-after'][0] ?? null;
        if ($raw !== null && trim($raw) !== '' && $retryAfter === null) {
            return false;
        }
        $status = $e->getStatus();
        $code = $e->getErrorCode();
        if ($status === 429) {
            return in_array($code, RateLimitException::TRANSIENT_CODES, true);
        }
        if ($status === 409) {
            return $code === 'idempotency_conflict';
        }
        if ($status === 503) {
            return $code === 'service_unavailable' || $retrySafe;
        }
        if (in_array($status, [500, 502, 504], true)) {
            return $retrySafe;
        }

        return false;
    }

    private function backoff(int $attempt, ?int $retryAfter): float
    {
        if ($retryAfter !== null) {
            return (float) max(0, min($retryAfter, self::MAX_RETRY_AFTER));
        }
        $ceiling = min(self::RETRY_CAP, self::RETRY_BASE * (2 ** $attempt));

        // Full jitter: anywhere between 0 and the ceiling.
        return $ceiling * (random_int(0, 1_000_000) / 1_000_000);
    }

    /**
     * Iterates every item of a paginated list, fetching pages as needed.
     *
     * @internal used by the generated `…All()` methods
     *
     * @param callable(array<string, mixed>): array<mixed> $fetch      fetches one page with the given query
     * @param array{style: string, param: string, items_field: string, next_field: string|null} $pagination
     * @param array<string, mixed>                                     $params
     *
     * @return \Generator<int, mixed>
     */
    public function paginate(callable $fetch, array $pagination, array $params, int $maxPages): \Generator
    {
        if ($maxPages < 1) {
            throw new InvalidArgumentException('max_pages must be at least 1.');
        }
        $param = $pagination['param'];
        $itemsField = $pagination['items_field'];
        $nextField = $pagination['next_field'];
        $seen = [];
        for ($page = 0; $page < $maxPages; $page++) {
            $result = $fetch($params);
            $items = $result[$itemsField] ?? [];
            if (!is_array($items)) {
                return;
            }
            foreach ($items as $item) {
                yield $item;
            }
            if ($pagination['style'] === 'page') {
                if (($result[$nextField] ?? false) !== true || $items === []) {
                    return;
                }
                $params[$param] = (int) ($params[$param] ?? 1) + 1;
                continue;
            }
            $next = $nextField === null ? null : ($result[$nextField] ?? null);
            if (!is_string($next) || $next === '' || isset($seen[$next])) {
                return;
            }
            $seen[$next] = true;
            $params[$param] = $next;
        }
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'apiKey' => '[redacted]',
            'baseUrl' => $this->baseUrl,
            'timeout' => $this->timeout,
            'maxRetries' => $this->maxRetries,
        ];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A Rampsend client holds an API key and cannot be serialized.');
    }

    public function __clone()
    {
        throw new \LogicException('Create a new Rampsend client instead of cloning one.');
    }

    // --- helpers -----------------------------------------------------------------------------

    private static function checkBaseUrl(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('base_url must be an absolute URL.');
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, self::LOCAL_HOSTS, true))) {
            throw new InvalidArgumentException('base_url must use https (plain http is only allowed for localhost).');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('base_url must not contain credentials, a query or a fragment.');
        }
        if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new InvalidArgumentException('base_url must not contain spaces or control characters.');
        }

        return rtrim($url, '/');
    }

    private static function checkRetries(mixed $retries): int
    {
        if (!is_int($retries) || $retries < 0 || $retries > 5) {
            throw new InvalidArgumentException('max_retries must be an integer from 0 to 5.');
        }

        return $retries;
    }

    private static function positiveFloat(mixed $v, string $name): float
    {
        if ((!is_int($v) && !is_float($v)) || $v <= 0 || $v > 600) {
            throw new InvalidArgumentException(sprintf('%s must be a number of seconds between 0 and 600.', $name));
        }

        return (float) $v;
    }

    /** @return array<string, string> */
    private static function checkHeaders(mixed $headers): array
    {
        if (!is_array($headers)) {
            throw new InvalidArgumentException('headers must be an array of name => value.');
        }
        $out = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]{1,100}$/', $name) !== 1) {
                throw new InvalidArgumentException('A header name is invalid.');
            }
            if (in_array(strtolower($name), self::RESERVED_HEADERS, true)) {
                throw new InvalidArgumentException(sprintf('The "%s" header is set by the library and cannot be overridden.', $name));
            }
            if (!is_string($value) || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1 || strlen($value) > 8192) {
                throw new InvalidArgumentException(sprintf('The value of the "%s" header is invalid (line breaks and control characters are not allowed).', $name));
            }
            $out[$name] = $value;
        }

        return $out;
    }

    private static function checkIdempotencyKey(mixed $key): string
    {
        if (!is_string($key) || preg_match('/^[\x21-\x7e](?:[\x20-\x7e]{0,253}[\x21-\x7e])?$/', $key) !== 1 || str_starts_with($key, 'flow:')) {
            throw new InvalidArgumentException('idempotency_key must be 1–255 printable ASCII characters and must not start with "flow:".');
        }

        return $key;
    }

    /** @internal */
    public static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** @param array<string, string|int> $params */
    private static function buildPath(string $template, array $params): string
    {
        $path = preg_replace_callback('/\{([A-Za-z0-9_]+)\}/', static function (array $m) use ($params): string {
            $name = $m[1];
            $value = $params[$name] ?? null;
            if (is_int($value)) {
                $value = (string) $value;
            }
            if (!is_string($value) || $value === '' || $value === '.' || $value === '..') {
                throw new InvalidArgumentException(sprintf('The path parameter "%s" must be a non-empty string.', $name));
            }

            return rawurlencode($value);
        }, $template);

        return (string) $path;
    }

    /**
     * Form style, exploded: lists repeat the name (`to=a&to=b`); deepObject parameters become
     * `name[key]=value`.
     *
     * @param array<string, mixed> $query
     * @param list<string>         $deepObject
     */
    private static function buildQuery(array $query, array $deepObject = []): string
    {
        $pairs = [];
        $scalar = static function (string $name, mixed $v): string {
            if (is_bool($v)) {
                return $v ? 'true' : 'false';
            }
            if (!is_scalar($v)) {
                throw new InvalidArgumentException(sprintf('The query parameter "%s" must be a plain value or a list of plain values.', $name));
            }

            return (string) $v;
        };
        foreach ($query as $k => $v) {
            $k = (string) $k;
            if ($v === null) {
                continue;
            }
            if (is_array($v) && in_array($k, $deepObject, true)) {
                foreach ($v as $sub => $item) {
                    if ($item === null) {
                        continue;
                    }
                    $pairs[] = rawurlencode($k) . '[' . rawurlencode((string) $sub) . ']=' . rawurlencode($scalar($k, $item));
                }
                continue;
            }
            if (is_array($v)) {
                if (!array_is_list($v)) {
                    throw new InvalidArgumentException(sprintf('The query parameter "%s" must be a value or a list of values.', $k));
                }
                foreach ($v as $item) {
                    $pairs[] = rawurlencode($k) . '=' . rawurlencode($scalar($k, $item));
                }
                continue;
            }
            $pairs[] = rawurlencode($k) . '=' . rawurlencode($scalar($k, $v));
        }

        return $pairs === [] ? '' : '?' . implode('&', $pairs);
    }

    /** @param array<mixed> $body */
    private static function encodeJson(array $body, string $kind): string
    {
        $value = $body;
        if ($body === [] && $kind !== 'array') {
            $value = new \stdClass();
        }
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('The request body could not be encoded as JSON: ' . $e->getMessage());
        }
    }

    /**
     * @internal
     *
     * @param array{param: string, default: int, max: int} $longPoll
     * @param array<string, mixed>                          $query
     */
    public static function longPollTimeout(array $longPoll, array $query): float
    {
        $wait = $longPoll['default'];
        $v = $query[$longPoll['param']] ?? null;
        if (is_int($v) || (is_string($v) && preg_match('/^-?\d+$/', $v) === 1)) {
            $wait = (int) $v;
        }
        $wait = max(0, $longPoll['max'] > 0 ? min($wait, $longPoll['max']) : $wait);

        return (float) $wait + self::LONG_POLL_SLACK;
    }

    /** @return array<mixed> */
    private static function decodeSuccess(Response $response): array
    {
        if ($response->body === '' || $response->status === 204) {
            return [];
        }
        try {
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new ApiException(
                'The API returned a response that is not valid JSON.',
                $response->status, 'invalid_response', null, null, $response->header('x-request-id'), null, [], $response->headers,
            );
        }

        return is_array($decoded) ? $decoded : ['value' => $decoded];
    }

    /** @internal */
    public static function toException(Response $response): ApiException
    {
        $body = [];
        if ($response->body !== '') {
            try {
                $decoded = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $body = $decoded;
                }
            } catch (\JsonException) {
                // not a problem document
            }
        }
        $status = $response->status;
        $code = isset($body['code']) && is_string($body['code']) ? $body['code'] : null;
        $title = isset($body['title']) && is_string($body['title']) ? $body['title'] : null;
        $detail = isset($body['detail']) && is_string($body['detail']) ? $body['detail']
            : (isset($body['error']) && is_string($body['error']) ? $body['error'] : null);
        $requestId = $response->header('x-request-id');
        $retryAfter = self::parseRetryAfter($response->header('retry-after'));

        if ($status >= 300 && $status < 400) {
            $message = sprintf('The API answered with a redirect (HTTP %d); redirects are never followed. Check base_url.', $status);
        } else {
            $message = $detail ?? $title ?? sprintf('The API answered HTTP %d.', $status);
            if ($code !== null) {
                $message = sprintf('%s (%s)', $message, $code);
            }
        }
        if ($requestId !== null) {
            $message .= sprintf(' [request %s]', $requestId);
        }

        $args = [$message, $status, $code, $title, $detail, $requestId, $retryAfter, $body, $response->headers];

        return match (true) {
            $status === 401 => new AuthenticationException(...$args),
            $status === 402 => new PaymentRequiredException(...$args),
            $status === 403 => new PermissionException(...$args),
            $status === 404 => new NotFoundException(...$args),
            $status === 409 && $code !== null && str_starts_with($code, 'confirm_') => new ConfirmationRequiredException(...$args),
            $status === 409 => new ConflictException(...$args),
            $status === 413 => new PayloadTooLargeException(...$args), // a ValidationException
            in_array($status, [400, 415, 422], true) => new ValidationException(...$args),
            $status === 429 => new RateLimitException(...$args),
            $status >= 500 => new ServerException(...$args),
            default => new ApiException(...$args),
        };
    }

    private static function parseRetryAfter(?string $value): ?int
    {
        $value = $value === null ? '' : trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            // Over 19 digits overflows; treat anything absurd as "a long time".
            return strlen($value) > 9 ? PHP_INT_MAX : (int) $value;
        }
        // Only a real HTTP date (RFC 9110 IMF-fixdate); anything else is unreadable (null).
        $dt = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \\G\\M\\T', $value, new \DateTimeZone('UTC'));

        return $dt === false ? null : max(0, $dt->getTimestamp() - time());
    }
}
