<?php

declare(strict_types=1);

namespace Rampsend\Tests;

use Rampsend\Exception\ConnectionException;
use Rampsend\Transport\Request;
use Rampsend\Transport\Response;
use Rampsend\Transport\Transport;

/** Answers from a queue and records every request. */
final class FakeTransport implements Transport
{
    /** @var list<Request> */
    public array $requests = [];

    /** @var list<Response|ConnectionException> */
    private array $queue = [];

    /** @param array<mixed>|string|null $body */
    public function respond(int $status, array|string|null $body = [], array $headers = []): self
    {
        $lower = [];
        foreach ($headers as $k => $v) {
            $lower[strtolower($k)] = [(string) $v];
        }
        $raw = is_string($body) ? $body : ($body === null ? '' : json_encode($body));
        $this->queue[] = new Response($status, $lower, $raw);

        return $this;
    }

    public function problem(int $status, string $code, array $headers = [], array $extra = []): self
    {
        return $this->respond($status, ['type' => 'about:blank', 'title' => 'Problem', 'status' => $status, 'detail' => "Detail for $code", 'code' => $code, 'error' => "Detail for $code"] + $extra, $headers + ['X-Request-Id' => 'req_123']);
    }

    public function fail(ConnectionException $e): self
    {
        $this->queue[] = $e;

        return $this;
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \LogicException('FakeTransport: no response queued');
        }
        if ($next instanceof ConnectionException) {
            throw $next;
        }

        return $next;
    }

    public function last(): Request
    {
        return $this->requests[count($this->requests) - 1];
    }
}
