<?php

declare(strict_types=1);

namespace Rampsend;

/** Shortcuts. `Rampsend\Rampsend::client('rs_live_…')` is the same as `new Rampsend\Client(…)`. */
final class Rampsend
{
    /** @param array<string, mixed> $options */
    public static function client(#[\SensitiveParameter] ?string $apiKey = null, array $options = []): Client
    {
        return new Client($apiKey, $options);
    }
}
