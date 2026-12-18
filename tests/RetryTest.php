<?php

declare(strict_types=1);

namespace Rampsend\Tests;

use Rampsend\Exception\ConnectionException;
use Rampsend\Exception\ConflictException;
use Rampsend\Exception\RateLimitException;
use Rampsend\Exception\ServerException;
use Rampsend\Exception\TimeoutException;

final class RetryTest extends TestCase
{
    public function testTransientRateLimitRetriedWithRetryAfter(): void
    {
        $c = $this->client();
        $this->transport->problem(429, 'rate_limited', ['Retry-After' => '3'])->respond(200, ['ok' => true]);
        self::assertSame(['ok' => true], $c->domains->list());
        self::assertCount(2, $this->transport->requests);
        self::assertSame([3.0], $this->sleeps);
    }

    public function testRecipientRateLimitRetried(): void
    {
        $c = $this->client();
        $this->transport->problem(429, 'recipient_rate_limited')->respond(200, []);
        $c->emails->send(['from' => 'a', 'to' => 'b', 'subject' => 'c']);
        self::assertCount(2, $this->transport->requests);
        self::assertLessThanOrEqual(0.5, $this->sleeps[0]);
    }

    /** @return list<array{string}> */
    public static function quotaCodes(): array
    {
        return array_map(fn ($c) => [$c], ['daily_limit_reached', 'plan_limit_reached', 'trial_limit_reached', 'agent_subscribe_limit', 'scheduled_limit_reached', 'upload_limit_reached', 'fetch_limit_reached', 'scheduled_storage_limit_reached']);
    }

    /** @dataProvider quotaCodes */
    #[\PHPUnit\Framework\Attributes\DataProvider('quotaCodes')]
    public function testQuotaCodesNeverRetried(string $code): void
    {
        $c = $this->client();
        $this->transport->problem(429, $code, ['Retry-After' => '1']);
        try {
            $c->domains->list();
            self::fail('no exception');
        } catch (RateLimitException $e) {
            self::assertTrue($e->quotaExceeded());
            self::assertSame($code, $e->getErrorCode());
        }
        self::assertCount(1, $this->transport->requests);
        self::assertSame([], $this->sleeps);
    }

    public function testRetryAfterAboveSixtySecondsNotRetried(): void
    {
        $c = $this->client();
        $this->transport->problem(429, 'rate_limited', ['Retry-After' => '61']);
        try {
            $c->domains->list();
            self::fail('no exception');
        } catch (RateLimitException $e) {
            self::assertFalse($e->quotaExceeded());
            self::assertSame(61, $e->getRetryAfter());
        }
        self::assertCount(1, $this->transport->requests);
    }

    /** @return list<array{string}> */
    public static function unreadableRetryAfter(): array
    {
        return [['abc'], ['-5'], ['1.5'], ['tomorrow'], ['99999999999999999999999'], ['10000000000']];
    }

    /** @dataProvider unreadableRetryAfter */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableRetryAfter')]
    public function testUnreadableOrHugeRetryAfterNotRetried(string $value): void
    {
        $c = $this->client();
        $this->transport->problem(429, 'rate_limited', ['Retry-After' => $value]);
        try {
            $c->domains->list();
            self::fail('no exception');
        } catch (RateLimitException) {
        }
        self::assertCount(1, $this->transport->requests);
        self::assertSame([], $this->sleeps);
    }

    public function testHttpDateRetryAfterIsHonoured(): void
    {
        $c = $this->client();
        $date = gmdate('D, d M Y H:i:s \G\M\T', time() + 5);
        $this->transport->problem(503, 'service_unavailable', ['Retry-After' => $date])->respond(200, []);
        $c->domains->list();
        self::assertCount(2, $this->transport->requests);
        self::assertGreaterThan(3.0, $this->sleeps[0]);
        self::assertLessThanOrEqual(5.0, $this->sleeps[0]);
    }

    public function testServiceUnavailableRetriedEvenForPost(): void
    {
        $c = $this->client();
        $this->transport->problem(503, 'service_unavailable')->respond(200, []);
        $c->lists->create(['name' => 'x']);
        self::assertCount(2, $this->transport->requests);
    }

    public function testPostWithoutIdempotencyNotRetriedOn500(): void
    {
        $c = $this->client();
        $this->transport->problem(500, 'internal_error');
        $this->expectException(ServerException::class);
        try {
            $c->lists->create(['name' => 'x']);
        } finally {
            self::assertCount(1, $this->transport->requests);
        }
    }

    public function testOtherUnavailableCodesOnlyWhenRetrySafe(): void
    {
        $c = $this->client();
        $this->transport->problem(503, 'storage_unavailable');
        try {
            $c->lists->create(['name' => 'x']);
            self::fail('no exception');
        } catch (ServerException) {
        }
        self::assertCount(1, $this->transport->requests);
    }

    public function testGetRetriedOn502UpToMaxRetries(): void
    {
        $c = $this->client();
        $this->transport->problem(502, 'internal_error')->problem(504, 'internal_error')->problem(500, 'internal_error');
        try {
            $c->domains->list();
            self::fail('no exception');
        } catch (ServerException $e) {
            self::assertSame(500, $e->getStatus());
        }
        self::assertCount(3, $this->transport->requests);
        self::assertCount(2, $this->sleeps);
        self::assertLessThanOrEqual(0.5, $this->sleeps[0]);
        self::assertLessThanOrEqual(1.0, $this->sleeps[1]);
    }

    public function testIdempotentPostRetriedOn500WithSameKey(): void
    {
        $c = $this->client();
        $this->transport->problem(500, 'internal_error')->fail(new TimeoutException('t'))->respond(200, ['id' => 'em_1']);
        $c->emails->send(['from' => 'a', 'to' => 'b', 'subject' => 'c']);
        self::assertCount(3, $this->transport->requests);
        $keys = array_map(fn ($r) => $r->header('idempotency-key'), $this->transport->requests);
        self::assertNotNull($keys[0]);
        self::assertSame([$keys[0], $keys[0], $keys[0]], $keys);
        self::assertSame($this->transport->requests[0]->body, $this->transport->requests[2]->body);
    }

    public function testEachCallGetsAFreshKey(): void
    {
        $c = $this->client();
        $this->transport->respond(200, [])->respond(200, []);
        $c->emails->send(['from' => 'a', 'to' => 'b', 'subject' => 'c']);
        $c->emails->send(['from' => 'a', 'to' => 'b', 'subject' => 'c']);
        self::assertNotSame($this->transport->requests[0]->header('idempotency-key'), $this->transport->requests[1]->header('idempotency-key'));
    }

    public function testIdempotencyConflictRetried(): void
    {
        $c = $this->client();
        $this->transport->problem(409, 'idempotency_conflict', ['Retry-After' => '1'])->respond(200, []);
        $c->emails->send(['from' => 'a', 'to' => 'b', 'subject' => 'c'], ['idempotency_key' => 'k1']);
        self::assertCount(2, $this->transport->requests);
        self::assertSame('k1', $this->transport->requests[1]->header('idempotency-key'));
    }

    public function testOtherConflictsNotRetried(): void
    {
        $c = $this->client();
        $this->transport->problem(409, 'email_not_cancelable');
        $this->expectException(ConflictException::class);
        $c->emails->cancel('em_1');
    }

    public function testConnectionErrorNotRetriedForUnsafePost(): void
    {
        $c = $this->client();
        $this->transport->fail(new ConnectionException('reset'));
        $this->expectException(ConnectionException::class);
        try {
            $c->lists->create(['name' => 'x']);
        } finally {
            self::assertCount(1, $this->transport->requests);
        }
    }

    public function testConnectionErrorRetriedForGet(): void
    {
        $c = $this->client();
        $this->transport->fail(new ConnectionException('reset'))->respond(200, []);
        $c->domains->list();
        self::assertCount(2, $this->transport->requests);
    }

    public function testMaxRetriesZero(): void
    {
        $c = $this->client(['max_retries' => 0]);
        $this->transport->problem(429, 'rate_limited');
        $this->expectException(RateLimitException::class);
        $c->domains->list();
    }

    public function testValidationNeverRetried(): void
    {
        $c = $this->client();
        $this->transport->problem(422, 'validation_error');
        try {
            $c->domains->list();
        } catch (\Throwable) {
        }
        self::assertCount(1, $this->transport->requests);
    }
}
