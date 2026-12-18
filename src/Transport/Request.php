<?php

declare(strict_types=1);

namespace Rampsend\Transport;

/**
 * One HTTP request as handed to a Transport. The Authorization header is held here but never
 * shown by var_dump / print_r / debug output, and the object refuses to be serialized.
 */
final class Request
{
    /**
     * Authorization values, held outside the objects so no dump of a request can show them.
     *
     * @var \WeakMap<self, array<string, string>>|null
     */
    private static ?\WeakMap $secrets = null;

    /** @var array<string, string> headers other than Authorization */
    private readonly array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        #[\SensitiveParameter] array $headers,
        public readonly ?string $body,
        public readonly float $timeout,
        public readonly float $connectTimeout,
    ) {
        $secret = [];
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $secret[$k] = $v;
                unset($headers[$k]);
            }
        }
        $this->headers = $headers;
        self::$secrets ??= new \WeakMap();
        self::$secrets[$this] = $secret;
    }

    /** @return array<string, string> every header, Authorization included */
    public function headers(): array
    {
        return (self::$secrets[$this] ?? []) + $this->headers;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers() as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        $headers = $this->headers;
        foreach (array_keys(self::$secrets[$this] ?? []) as $k) {
            $headers[$k] = '[redacted]';
        }

        return ['method' => $this->method, 'url' => $this->url, 'headers' => $headers, 'body' => $this->body];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A Rampsend request carries credentials and cannot be serialized.');
    }
}
