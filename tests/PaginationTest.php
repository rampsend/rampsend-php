<?php

declare(strict_types=1);

namespace Rampsend\Tests;

final class PaginationTest extends TestCase
{
    public function testCursorPagination(): void
    {
        $c = $this->client();
        $this->transport
            ->respond(200, ['data' => [['id' => 1], ['id' => 2]], 'next_cursor' => 'c2'])
            ->respond(200, ['data' => [['id' => 3]], 'next_cursor' => null]);
        $ids = array_map(fn ($e) => $e['id'], iterator_to_array($c->emails->listAll(['limit' => 2]), false));
        self::assertSame([1, 2, 3], $ids);
        self::assertStringEndsWith('/emails?limit=2', $this->transport->requests[0]->url);
        self::assertStringEndsWith('/emails?limit=2&cursor=c2', $this->transport->requests[1]->url);
    }

    public function testAfterPaginationWithPathParam(): void
    {
        $c = $this->client();
        $this->transport
            ->respond(200, ['data' => ['a'], 'next_cursor' => 'n1'])
            ->respond(200, ['data' => ['b'], 'next_cursor' => '']);
        self::assertSame(['a', 'b'], iterator_to_array($c->segments->profiles->listAll('seg 1'), false));
        self::assertStringEndsWith('/segments/seg%201/profiles?after=n1', $this->transport->requests[1]->url);
    }

    public function testPagePagination(): void
    {
        $c = $this->client();
        $this->transport
            ->respond(200, ['data' => ['a'], 'page' => 1, 'has_more' => true])
            ->respond(200, ['data' => ['b'], 'page' => 2, 'has_more' => false]);
        self::assertSame(['a', 'b'], iterator_to_array($c->profiles->listAll(), false));
        self::assertStringEndsWith('/profiles?page=2', $this->transport->requests[1]->url);
    }

    public function testPageCapAndRepeatedCursorStop(): void
    {
        $c = $this->client();
        for ($i = 0; $i < 5; $i++) {
            $this->transport->respond(200, ['data' => [$i], 'next_cursor' => 'c' . $i]);
        }
        self::assertSame([0, 1, 2], iterator_to_array($c->emails->listAll([], [], 3), false));

        $c = $this->client();
        $this->transport
            ->respond(200, ['data' => [1], 'next_cursor' => 'same'])
            ->respond(200, ['data' => [2], 'next_cursor' => 'same']);
        self::assertSame([1, 2], iterator_to_array($c->emails->listAll(), false));
        self::assertCount(2, $this->transport->requests);
    }
}
