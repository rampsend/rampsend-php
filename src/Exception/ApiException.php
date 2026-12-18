<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/**
 * The API answered with an error (RFC 9457 problem details). `code` is the stable,
 * machine-readable error code (e.g. `validation_error`); branch on it, not on the message.
 */
class ApiException extends RampsendException
{
    /**
     * @param array<string, mixed>        $body    the decoded problem document ([] when not JSON)
     * @param array<string, list<string>> $headers response headers, lower-case names
     */
    public function __construct(
        string $message,
        private readonly int $status,
        private readonly ?string $errorCode,
        private readonly ?string $title,
        private readonly ?string $detail,
        private readonly ?string $requestId,
        private readonly ?int $retryAfter,
        private readonly array $body,
        private readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** The API error code, e.g. `not_found` (null when the answer wasn't a problem document). */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getDetail(): ?string
    {
        return $this->detail;
    }

    /** Quote this id when contacting support. */
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    /** Seconds the API asked to wait (Retry-After), if any. */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    /**
     * Field-level problems: each has a JSON `pointer` into your request (e.g. `#/to/0`) and a
     * message. Empty when the API didn't name a field.
     *
     * @return list<array<string, mixed>>
     */
    public function getErrors(): array
    {
        $errors = $this->body['errors'] ?? [];
        if (!is_array($errors) || !array_is_list($errors)) {
            return [];
        }

        return array_values(array_filter($errors, 'is_array'));
    }

    /** @return array<string, mixed> */
    public function getBody(): array
    {
        return $this->body;
    }

    /** @return array<string, list<string>> */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
