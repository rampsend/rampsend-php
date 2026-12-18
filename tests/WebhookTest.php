<?php

declare(strict_types=1);

namespace Rampsend\Tests;

use PHPUnit\Framework\TestCase;
use Rampsend\Exception\WebhookVerificationException;
use Rampsend\Webhook;

final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const OTHER = 'whsec_c2VjcmV0LXR3by1zZWNyZXQtdHdvLXNlY3JldA==';
    private const NOW = 1_766_000_000;
    private const BODY = '{"type":"email.delivered","data":{"email_id":"em_1"}}';

    /** HMAC computed independently of Webhook::sign. */
    private static function sig(string $secret, string $id, int $ts, string $body): string
    {
        $key = base64_decode(substr($secret, 6), true);

        return base64_encode(hash_hmac('sha256', "$id.$ts.$body", (string) $key, true));
    }

    private function headers(string $sig, int $ts = self::NOW): array
    {
        return ['Webhook-Id' => 'evt_1', 'Webhook-Timestamp' => (string) $ts, 'Webhook-Signature' => $sig];
    }

    /** The published Standard Webhooks test vector (the same one their reference libraries use). */
    public function testStandardWebhooksVector(): void
    {
        $headers = [
            'webhook-id' => 'msg_p5jXN8AQM9LWM0D4loKWxJek',
            'webhook-timestamp' => '1614265330',
            'webhook-signature' => 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
        ];
        $event = Webhook::verify('{"test": 2432232314}', $headers, 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 300, 1614265330);
        self::assertSame(['test' => 2432232314], $event);

        // Tolerance holds in both directions.
        Webhook::verify('{"test": 2432232314}', $headers, 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 300, 1614265330 + 300);
        Webhook::verify('{"test": 2432232314}', $headers, 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 300, 1614265330 - 300);
        foreach ([1614265330 + 301, 1614265330 - 301] as $now) {
            try {
                Webhook::verify('{"test": 2432232314}', $headers, 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 300, $now);
                self::fail('expected a tolerance failure');
            } catch (WebhookVerificationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testParsedPayloadIsRefused(): void
    {
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify(['test' => 1], ['webhook-id' => 'x'], 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw');
    }

    public function testClientWebhooksVerify(): void
    {
        $c = new \Rampsend\Client('rs_test_key', ['transport' => new FakeTransport()]);
        $secret = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
        $body = '{"type":"email.delivered"}';
        $event = $c->webhooks->verify($body, Webhook::sign($body, $secret, 'evt_1'), $secret);
        self::assertSame('email.delivered', $event['type']);
    }

    public function testValid(): void
    {
        $h = $this->headers('v1,' . self::sig(self::SECRET, 'evt_1', self::NOW, self::BODY));
        $event = Webhook::verify(self::BODY, $h, self::SECRET, 300, self::NOW + 10);
        self::assertSame('email.delivered', $event['type']);
    }

    public function testSignMatchesIndependentHmac(): void
    {
        $h = Webhook::sign(self::BODY, self::SECRET, 'evt_1', self::NOW);
        self::assertSame('v1,' . self::sig(self::SECRET, 'evt_1', self::NOW, self::BODY), $h['webhook-signature']);
    }

    public function testPsrStyleHeaderArrays(): void
    {
        $h = ['webhook-id' => ['evt_1'], 'webhook-timestamp' => [(string) self::NOW], 'webhook-signature' => ['v1,' . self::sig(self::SECRET, 'evt_1', self::NOW, self::BODY)]];
        self::assertIsArray(Webhook::verify(self::BODY, $h, self::SECRET, 300, self::NOW));
    }

    public function testTamperedBody(): void
    {
        $h = $this->headers('v1,' . self::sig(self::SECRET, 'evt_1', self::NOW, self::BODY));
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify(str_replace('em_1', 'em_2', self::BODY), $h, self::SECRET, 300, self::NOW);
    }

    public function testWrongSecretAndWrongId(): void
    {
        $h = $this->headers('v1,' . self::sig(self::OTHER, 'evt_1', self::NOW, self::BODY));
        try {
            Webhook::verify(self::BODY, $h, self::SECRET, 300, self::NOW);
            self::fail('accepted');
        } catch (WebhookVerificationException) {
        }
        $h = $this->headers('v1,' . self::sig(self::SECRET, 'evt_1', self::NOW, self::BODY));
        $h['Webhook-Id'] = 'evt_2';
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify(self::BODY, $h, self::SECRET, 300, self::NOW);
    }

    public function testOldAndFutureTimestamps(): void
    {
        $h = $this->headers('v1,' . self::sig(self::SECRET, 'evt_1', self::NOW, self::BODY));
        foreach ([self::NOW + 301, self::NOW - 301] as $now) {
            try {
                Webhook::verify(self::BODY, $h, self::SECRET, 300, $now);
                self::fail('accepted at ' . $now);
            } catch (WebhookVerificationException $e) {
                self::assertStringContainsString('tolerance', $e->getMessage());
            }
        }
    }

    public function testRotatedSecretsSeveralSignatures(): void
    {
        $sig = 'v1,' . self::sig(self::OTHER, 'evt_1', self::NOW, self::BODY) . ' v1,' . self::sig(self::SECRET, 'evt_1', self::NOW, self::BODY);
        self::assertIsArray(Webhook::verify(self::BODY, $this->headers($sig), self::SECRET, 300, self::NOW));
        self::assertIsArray(Webhook::verify(self::BODY, $this->headers($sig), self::OTHER, 300, self::NOW));
    }

    public function testOtherVersionsIgnored(): void
    {
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify(self::BODY, $this->headers('v2,' . self::sig(self::SECRET, 'evt_1', self::NOW, self::BODY)), self::SECRET, 300, self::NOW);
    }

    public function testRampsendSignatureHeader(): void
    {
        $s = self::sig(self::SECRET, 'evt_1', self::NOW, self::BODY);
        $h = ['webhook-id' => 'evt_1', 'Rampsend-Signature' => 't=' . self::NOW . ',v1=' . self::sig(self::OTHER, 'evt_1', self::NOW, self::BODY) . ',v1=' . $s];
        self::assertIsArray(Webhook::verify(self::BODY, $h, self::SECRET, 300, self::NOW));

        $h['webhook-timestamp'] = (string) (self::NOW + 1);
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify(self::BODY, $h, self::SECRET, 300, self::NOW);
    }

    public function testMissingHeadersAndBadSecret(): void
    {
        foreach ([[], ['webhook-id' => 'evt_1'], ['webhook-id' => 'evt_1', 'webhook-signature' => 'v1,abc']] as $h) {
            try {
                Webhook::verify(self::BODY, $h, self::SECRET, 300, self::NOW);
                self::fail('accepted');
            } catch (WebhookVerificationException) {
            }
        }
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify(self::BODY, $this->headers('v1,x'), 'whsec_short', 300, self::NOW);
    }
}
