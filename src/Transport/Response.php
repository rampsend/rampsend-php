<?php

declare(strict_types=1);

namespace Rampsend\Transport;

/** A raw HTTP response. Header names are lower-case. */
final class Response
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function header(string $name): ?string
    {
        $values = $this->headers[strtolower($name)] ?? [];

        return $values === [] ? null : $values[count($values) - 1];
    }
}
