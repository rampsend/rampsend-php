<?php

declare(strict_types=1);

namespace Rampsend\Tests;

use Rampsend\Client;
use Rampsend\Exception\InvalidArgumentException;
use Rampsend\Rampsend;

final class RequestTest extends TestCase
{
    public function testSendBuildsAuthenticatedJsonPost(): void
    {
        $c = $this->client();
        $this->transport->respond(200, ['id' => 'em_1'], ['X-Request-Id' => 'req_9']);

        $out = $c->emails->send(['from' => 'Acme <hi@acme.test>', 'to' => 'ada@example.com', 'subject' => 'Hi', 'html' => '<p>é/</p>']);

        self::assertSame(['id' => 'em_1'], $out);
        $r = $this->transport->last();
        self::assertSame('POST', $r->method);
        self::assertSame('https://app.rampsend.com/api/v1/emails', $r->url);
        self::assertSame('Bearer ' . self::KEY, $r->header('authorization'));
        self::assertSame('application/json', $r->header('content-type'));
        self::assertSame('rampsend-php/' . Client::VERSION, $r->header('user-agent'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) $r->header('idempotency-key'));
        self::assertSame('{"from":"Acme <hi@acme.test>","to":"ada@example.com","subject":"Hi","html":"<p>é/</p>"}', $r->body);
        self::assertSame('req_9', $c->lastRequestId());
    }

    public function testGetWithQueryAndEncodedPathParam(): void
    {
        $c = $this->client();
        $this->transport->respond(200, ['data' => []]);
        $c->automations->runs->list('a b/../c', ['status' => 'waiting', 'limit' => 10, 'skip' => null]);
        self::assertSame('https://app.rampsend.com/api/v1/flows/a%20b%2F..%2Fc/runs?status=waiting&limit=10', $this->transport->last()->url);
        self::assertNull($this->transport->last()->body);
        self::assertNull($this->transport->last()->header('idempotency-key'));
    }

    public function testQueryBoolsAndLists(): void
    {
        $c = $this->client();
        $this->transport->respond(200, []);
        $c->webhooks->listEventTypes(['schemas' => true]);
        self::assertStringEndsWith('/webhook-event-types?schemas=true', $this->transport->last()->url);
        $this->transport->respond(200, []);
        $c->analytics->exploreByQuery(['measures' => 'delivered,opened']);
        self::assertStringEndsWith('/analytics/explore?measures=delivered%2Copened', $this->transport->last()->url);
    }

    public function testListsRepeatAndDeepObjectsUseBrackets(): void
    {
        $c = $this->client();
        $this->transport->respond(200, ['data' => [], 'next_cursor' => null]);
        $c->emails->list(['to' => ['a@example.com', 'b@example.com'], 'tag' => ['plan' => 'pro', 'source' => 'app'], 'limit' => 5]);
        self::assertStringEndsWith(
            '/emails?to=a%40example.com&to=b%40example.com&tag[plan]=pro&tag[source]=app&limit=5',
            $this->transport->last()->url,
        );
    }

    public function testBodiesOverTheApiLimitAreRefusedBeforeSending(): void
    {
        $c = $this->client();
        try {
            $c->emails->send(['from' => 'a@acme.test', 'to' => 'b@example.com', 'subject' => 'x', 'html' => str_repeat('a', 4_000_001)]);
            self::fail('expected an exception');
        } catch (\Rampsend\Exception\InvalidArgumentException $e) {
            self::assertStringContainsString('4000000', $e->getMessage());
        }
        self::assertSame([], $this->transport->requests);
    }

    public function testPerCallMaxRetriesAndTimeout(): void
    {
        $c = $this->client();
        $this->transport->respond(503, ['code' => 'service_unavailable']);
        $this->transport->respond(200, []);
        try {
            $c->account->get(['max_retries' => 0, 'timeout' => 5]);
            self::fail('expected an exception');
        } catch (\Rampsend\Exception\ServerException $e) {
            self::assertSame('service_unavailable', $e->getErrorCode());
        }
        self::assertCount(1, $this->transport->requests);
        self::assertSame(5.0, $this->transport->last()->timeout);
    }

    public function testBaseUrlFromEnvironment(): void
    {
        putenv('RAMPSEND_BASE_URL=http://localhost:8080/api/v1/');
        try {
            $c = new Client(self::KEY, ['transport' => new FakeTransport()]);
            self::assertSame('http://localhost:8080/api/v1', $c->baseUrl());
            putenv('RAMPSEND_BASE_URL=http://evil.example/api');
            $this->expectException(\Rampsend\Exception\InvalidArgumentException::class);
            new Client(self::KEY, ['transport' => new FakeTransport()]);
        } finally {
            putenv('RAMPSEND_BASE_URL');
        }
    }

    public function testDefaultTimeoutIsThirtySeconds(): void
    {
        $c = $this->client();
        $this->transport->respond(200, []);
        $c->account->get();
        self::assertSame(30.0, $this->transport->last()->timeout);
    }

    public function testEmptyBodyIsObjectAndBatchIsList(): void
    {
        $c = $this->client();
        $this->transport->respond(200, []);
        $c->webhooks->rotateSecret('wh_1');
        self::assertSame('{}', $this->transport->last()->body);

        $this->transport->respond(200, ['data' => []]);
        $c->emails->batch->send([['from' => 'a@acme.test', 'to' => 'b@example.com', 'subject' => 'x']], ['batch_validation' => 'permissive']);
        $r = $this->transport->last();
        self::assertStringStartsWith('[{', (string) $r->body);
        self::assertSame('permissive', $r->header('x-batch-validation'));
        self::assertStringEndsWith('/emails/batch', $r->url);
    }

    public function testNoBodyPostSendsNothing(): void
    {
        $c = $this->client();
        $this->transport->respond(200, []);
        $c->domains->check('dom_1');
        self::assertNull($this->transport->last()->body);
        self::assertNull($this->transport->last()->header('content-type'));
    }

    public function testDeleteWithBody(): void
    {
        $c = $this->client();
        $this->transport->respond(200, []);
        $c->lists->profiles->remove('l1', ['profile_ids' => ['p1']]);
        self::assertSame('DELETE', $this->transport->last()->method);
        self::assertSame('{"profile_ids":["p1"]}', $this->transport->last()->body);
    }

    public function testUserIdempotencyKeyWins(): void
    {
        $c = $this->client();
        $this->transport->respond(200, []);
        $c->events->track(['metric' => 'Signed Up', 'profile' => ['email' => 'a@example.com']], ['idempotency_key' => 'order-42']);
        self::assertSame('order-42', $this->transport->last()->header('idempotency-key'));
    }

    public function testBadIdempotencyKeysRefused(): void
    {
        $c = $this->client();
        foreach (['', 'flow:abc', "a\nb", str_repeat('a', 256), ' lead'] as $bad) {
            try {
                $c->emails->send(['from' => 'a', 'to' => 'b', 'subject' => 'c'], ['idempotency_key' => $bad]);
                self::fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException) {
                self::assertCount(0, $this->transport->requests);
            }
        }
    }

    public function testIdempotencyKeyOnOpWithoutOneRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->domains->list(['idempotency_key' => 'x']);
    }

    public function testUnknownOptionRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->domains->list(['idempotencyKey' => 'typo']);
    }

    public function testEmptyAndDotPathParamsRefused(): void
    {
        $c = $this->client();
        foreach (['', '.', '..'] as $bad) {
            try {
                $c->emails->get($bad);
                self::fail('accepted ' . $bad);
            } catch (InvalidArgumentException) {
            }
        }
        self::assertCount(0, $this->transport->requests);
    }

    public function testCustomHeadersValidated(): void
    {
        $c = $this->client();
        foreach ([['Authorization' => 'Bearer other'], ['X-Ok' => "a\r\nX-Evil: 1"], ['Bad Name' => 'x'], ['Idempotency-Key' => 'x']] as $h) {
            try {
                $c->account->get(['headers' => $h]);
                self::fail('accepted ' . json_encode($h));
            } catch (InvalidArgumentException) {
            }
        }
        $this->transport->respond(200, []);
        $c->account->get(['headers' => ['X-Trace' => 'abc']]);
        self::assertSame('abc', $this->transport->last()->header('x-trace'));
        self::assertSame('Bearer ' . self::KEY, $this->transport->last()->header('authorization'));
    }

    public function testBaseUrlMustBeHttps(): void
    {
        foreach (['http://app.rampsend.com/api/v1', 'ftp://x', 'https://user:pw@host/api', 'https://host/api?x=1', 'not a url'] as $bad) {
            try {
                new Client(self::KEY, ['base_url' => $bad, 'transport' => new FakeTransport()]);
                self::fail('accepted ' . $bad);
            } catch (InvalidArgumentException $e) {
                self::assertStringNotContainsString(self::KEY, $e->getMessage());
            }
        }
        $c = new Client(self::KEY, ['base_url' => 'http://localhost:3000/api/v1/', 'transport' => new FakeTransport()]);
        self::assertSame('http://localhost:3000/api/v1', $c->baseUrl());
        new Client(self::KEY, ['base_url' => 'http://127.0.0.1:3000/api/v1', 'transport' => new FakeTransport()]);
    }

    public function testKeyRequiredAndValidated(): void
    {
        $prev = getenv('RAMPSEND_API_KEY');
        putenv('RAMPSEND_API_KEY');
        try {
            try {
                new Client(null, ['transport' => new FakeTransport()]);
                self::fail('no key accepted');
            } catch (InvalidArgumentException) {
            }
            foreach (["rs_live_x\r\nX-Evil: 1", 'rs live', ''] as $bad) {
                try {
                    new Client($bad, ['transport' => new FakeTransport()]);
                    self::fail('accepted bad key');
                } catch (InvalidArgumentException $e) {
                    self::assertStringNotContainsString('rs_live_x', $e->getMessage());
                }
            }
            putenv('RAMPSEND_API_KEY=rs_live_fromenv');
            $t = new FakeTransport();
            $t->respond(200, []);
            Rampsend::client(null, ['transport' => $t])->account->get();
            self::assertSame('Bearer rs_live_fromenv', $t->last()->header('authorization'));
        } finally {
            $prev === false ? putenv('RAMPSEND_API_KEY') : putenv("RAMPSEND_API_KEY=$prev");
        }
    }

    public function testUnknownClientOptionRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Client(self::KEY, ['verify' => false]);
    }
}
