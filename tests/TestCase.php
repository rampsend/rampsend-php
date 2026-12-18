<?php

declare(strict_types=1);

namespace Rampsend\Tests;

use Rampsend\Client;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected const KEY = 'rs_test_0123456789abcdef';

    protected FakeTransport $transport;
    /** @var list<float> */
    protected array $sleeps = [];

    protected function client(array $options = []): Client
    {
        $this->transport = new FakeTransport();
        $this->sleeps = [];

        return new Client(self::KEY, $options + [
            'transport' => $this->transport,
            'sleeper' => function (float $s): void {
                $this->sleeps[] = $s;
            },
        ]);
    }
}
