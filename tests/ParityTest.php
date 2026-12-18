<?php

declare(strict_types=1);

namespace Rampsend\Tests;

use Rampsend\Confirmation;
use Rampsend\Exception\NotFoundException;

final class ParityTest extends TestCase
{
    public function testTextResponseIsReturnedAsString(): void
    {
        $client = $this->client();
        $this->transport->respond(200, "email,status\nada@example.com,ok\n", ['Content-Type' => 'text/csv']);
        $csv = $client->imports->getResultsCsv('imp_1');
        self::assertSame("email,status\nada@example.com,ok\n", $csv);
        self::assertStringStartsWith('text/csv', (string) $this->transport->last()->header('Accept'));
    }

    public function testTextOperationStillParsesJsonErrors(): void
    {
        $client = $this->client();
        $this->transport->problem(404, 'not_found');
        try {
            $client->migrations->getIssuesCsv('m_1');
            self::fail('expected an exception');
        } catch (NotFoundException $e) {
            self::assertSame('not_found', $e->getErrorCode());
            self::assertSame('req_123', $e->getRequestId());
        }
    }

    public function testLongPollStretchesTheTimeout(): void
    {
        $client = $this->client(['timeout' => 5]);
        $this->transport->respond(200, ['messages' => []]);
        $client->inboxes->waitForMessages('in_1', ['timeout' => 40]);
        self::assertSame(55.0, $this->transport->last()->timeout);

        $this->transport->respond(200, ['messages' => []]);
        $client->inboxes->waitForMessages('in_1');
        self::assertSame(40.0, $this->transport->last()->timeout, 'default wait 25 s + 15 s');

        $this->transport->respond(200, ['messages' => []]);
        $client->inboxes->waitForMessages('in_1', ['timeout' => 999]);
        self::assertSame(65.0, $this->transport->last()->timeout, 'clamped to the 50 s maximum');

        $this->transport->respond(200, ['messages' => []]);
        $client->inboxes->waitForMessages('in_1', ['timeout' => 40], ['timeout' => 3]);
        self::assertSame(3.0, $this->transport->last()->timeout, 'the caller\'s timeout wins');

        $this->transport->respond(200, []);
        $client->inboxes->list();
        self::assertSame(5.0, $this->transport->last()->timeout);
    }

    public function testTwoStepAnswerIsASuccessAndNeverAutoConfirmed(): void
    {
        $client = $this->client();
        $this->transport->respond(202, [
            'action_required' => 'confirm', 'summary' => ['Send to 1,204 people'], 'counts' => ['recipients' => 1204],
            'confirm_token' => 'ct_123', 'expires_at' => '2026-12-18T17:00:00Z', 'confirmed' => false,
        ]);
        $first = $client->campaigns->send('c1');
        $confirmation = Confirmation::from($first);
        self::assertNotNull($confirmation);
        self::assertTrue(Confirmation::required($first));
        self::assertSame('ct_123', $confirmation->confirmToken);
        self::assertSame(['Send to 1,204 people'], $confirmation->summary);
        self::assertSame(['recipients' => 1204], $confirmation->counts);
        self::assertCount(1, $this->transport->requests, 'the SDK must not confirm by itself');

        $this->transport->respond(200, ['id' => 'c1', 'status' => 'sending', 'recipients' => 1204]);
        $second = $client->campaigns->send('c1', ['confirm_token' => $confirmation->confirmToken]);
        self::assertNull(Confirmation::from($second));
        self::assertSame('sending', $second['status']);
        self::assertSame('ct_123', json_decode((string) $this->transport->last()->body, true)['confirm_token']);
    }
}
