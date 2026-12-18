<?php

declare(strict_types=1);

namespace Rampsend\Transport;

use Rampsend\Exception\ConnectionException;
use Rampsend\Exception\TimeoutException;

/**
 * The default transport (ext-curl). Redirects are never followed, TLS peer and host checks
 * are always on, only http(s) is spoken, and the response body is capped.
 */
final class CurlTransport implements Transport
{
    /** Responses larger than this are refused (bytes). */
    public const MAX_RESPONSE_BYTES = 50 * 1024 * 1024;

    public function __construct(private readonly int $maxResponseBytes = self::MAX_RESPONSE_BYTES)
    {
        if (!\function_exists('curl_init')) {
            throw new ConnectionException('The Rampsend library needs the PHP curl extension.');
        }
    }

    public function send(#[\SensitiveParameter] Request $request): Response
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new ConnectionException('Could not start an HTTP request.');
        }

        $headers = [];
        foreach ($request->headers() as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        // Without this curl sends "Expect: 100-continue" for large bodies.
        $headers[] = 'Expect:';

        $body = '';
        $tooLarge = false;
        $max = $this->maxResponseBytes;
        $responseHeaders = [];

        curl_setopt_array($ch, [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil($request->connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) ceil($request->timeout * 1000),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $trimmed = trim($line);
                if (str_starts_with($trimmed, 'HTTP/')) {
                    $responseHeaders = []; // a new (e.g. after 100 Continue) status line
                } elseif ($trimmed !== '' && str_contains($trimmed, ':')) {
                    [$k, $v] = explode(':', $trimmed, 2);
                    $responseHeaders[strtolower(trim($k))][] = trim($v);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooLarge, $max): int {
                if (strlen($body) + strlen($chunk) > $max) {
                    $tooLarge = true;

                    return 0; // aborts the transfer
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        if (\defined('CURLOPT_REDIR_PROTOCOLS')) {
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, 0);
        }
        if ($request->body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $request->body);
        }

        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($tooLarge) {
            throw new ConnectionException('The response was larger than the library accepts.');
        }
        if ($ok === false || $errno !== 0) {
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new TimeoutException('The request to Rampsend timed out.');
            }
            // curl_error() can include the URL; the URL holds no secret, but keep it generic.
            throw new ConnectionException(sprintf('Could not reach Rampsend (network error %d).', $errno));
        }

        return new Response($status, $responseHeaders, $body);
    }
}
