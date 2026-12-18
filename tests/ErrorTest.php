<?php

declare(strict_types=1);

namespace Rampsend\Tests;

use Rampsend\Exception;

final class ErrorTest extends TestCase
{
    /** @return array<string, array{int, string, class-string}> */
    public static function cases(): array
    {
        return [
            'auth' => [401, 'invalid_api_key', Exception\AuthenticationException::class],
            'payment' => [402, 'allowance_exhausted', Exception\PaymentRequiredException::class],
            'permission' => [403, 'missing_scope', Exception\PermissionException::class],
            'not found' => [404, 'not_found', Exception\NotFoundException::class],
            'conflict' => [409, 'email_locked', Exception\ConflictException::class],
            'confirm' => [409, 'confirm_required', Exception\ConfirmationRequiredException::class],
            'too large' => [413, 'payload_too_large', Exception\PayloadTooLargeException::class],
            'invalid body' => [400, 'invalid_body', Exception\ValidationException::class],
            'media' => [415, 'unsupported_media_type', Exception\ValidationException::class],
            'validation' => [422, 'validation_error', Exception\ValidationException::class],
            'rate' => [429, 'daily_limit_reached', Exception\RateLimitException::class],
            'server' => [500, 'internal_error', Exception\ServerException::class],
            'teapot' => [418, 'whatever', Exception\ApiException::class],
        ];
    }

    /** @dataProvider cases */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testMapping(int $status, string $code, string $class): void
    {
        $c = $this->client(['max_retries' => 0]);
        $this->transport->problem($status, $code);
        try {
            $c->lists->create(['name' => 'x']);
            self::fail('no exception');
        } catch (Exception\ApiException $e) {
            self::assertSame($class, $e::class);
            self::assertSame($status, $e->getStatus());
            self::assertSame($code, $e->getErrorCode());
            self::assertSame('req_123', $e->getRequestId());
            self::assertSame("Detail for $code", $e->getDetail());
            self::assertStringContainsString($code, $e->getMessage());
            self::assertInstanceOf(Exception\RampsendException::class, $e);
        }
    }

    public function testConfirmationRequiredExposesTokenAndNeverConfirms(): void
    {
        $c = $this->client();
        $this->transport->problem(409, 'confirm_required', [], ['summary' => 'Reply to ada@example.com', 'confirm_token' => 'ct_abc']);
        try {
            $c->threads->reply('t1', ['text' => 'hello']);
            self::fail('no exception');
        } catch (Exception\ConfirmationRequiredException $e) {
            self::assertSame('ct_abc', $e->getConfirmToken());
            self::assertSame('Reply to ada@example.com', $e->getSummary());
        }
        self::assertCount(1, $this->transport->requests);
    }

    public function testRedirectIsAnErrorAndNotFollowed(): void
    {
        $c = $this->client();
        $this->transport->respond(302, '', ['Location' => 'https://evil.example/steal']);
        try {
            $c->domains->list();
            self::fail('no exception');
        } catch (Exception\ApiException $e) {
            self::assertSame(302, $e->getStatus());
            self::assertStringContainsString('redirect', $e->getMessage());
        }
        self::assertCount(1, $this->transport->requests);
    }

    public function testNonJsonErrorBody(): void
    {
        $c = $this->client(['max_retries' => 0]);
        $this->transport->respond(502, '<html>bad gateway</html>');
        try {
            $c->lists->create(['name' => 'x']);
            self::fail('no exception');
        } catch (Exception\ServerException $e) {
            self::assertNull($e->getErrorCode());
            self::assertSame([], $e->getBody());
        }
    }

    public function testNonJsonSuccessBodyRefused(): void
    {
        $c = $this->client();
        $this->transport->respond(200, 'not json');
        $this->expectException(Exception\ApiException::class);
        $c->domains->list();
    }

    public function testEmptySuccessBody(): void
    {
        $c = $this->client();
        $this->transport->respond(204, null);
        self::assertSame([], $c->domains->remove('d1'));
    }

    public function testFieldPointersAndClientSideCodes(): void
    {
        $c = $this->client();
        $this->transport->respond(422, [
            'code' => 'validation_error', 'detail' => 'Check the fields.',
            'errors' => [['pointer' => '#/to/1', 'detail' => 'Not an email address.', 'code' => 'invalid_recipient']],
        ]);
        try {
            $c->emails->send(['from' => 'a@acme.test', 'to' => ['b@example.com', 'nope'], 'subject' => 'x']);
            self::fail('expected an exception');
        } catch (\Rampsend\Exception\ValidationException $e) {
            self::assertSame('validation_error', $e->getErrorCode());
            self::assertSame('#/to/1', $e->getErrors()[0]['pointer']);
        }

        self::assertSame('network_error', (new \Rampsend\Exception\ConnectionException('x'))->getErrorCode());
        self::assertSame('timeout', (new \Rampsend\Exception\TimeoutException('x'))->getErrorCode());
        self::assertInstanceOf(\Rampsend\Exception\ValidationException::class, new \Rampsend\Exception\PayloadTooLargeException('x', 413, 'payload_too_large', null, null, null, null, []));

        $this->transport->respond(200, 'not json');
        try {
            $c->account->get();
            self::fail('expected an exception');
        } catch (\Rampsend\Exception\ApiException $e) {
            self::assertSame('invalid_response', $e->getErrorCode());
        }
    }

    public function testInternalErrorOnlyRetriedWhenRetrySafe(): void
    {
        $c = $this->client();
        $this->transport->respond(500, ['code' => 'internal_error']);
        try {
            $c->lists->create(['name' => 'x']);
            self::fail('expected an exception');
        } catch (\Rampsend\Exception\ServerException) {
            self::assertCount(1, $this->transport->requests);
        }
    }
}
