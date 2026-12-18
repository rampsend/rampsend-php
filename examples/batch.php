<?php

// Send several emails in one call. Run: RAMPSEND_API_KEY=rs_… php examples/batch.php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Rampsend\Rampsend;

$rampsend = Rampsend::client();

$people = ['ada@example.com' => 'Ada', 'alan@example.com' => 'Alan'];

$emails = [];
foreach ($people as $address => $name) {
    $emails[] = [
        'from' => 'Acme <hello@acme.com>',
        'to' => $address,
        'subject' => "Welcome, {$name}",
        'text' => "Hi {$name}, thanks for joining.",
    ];
}

// One idempotency key for the whole batch: rerunning this script with the same key won't send twice.
$result = $rampsend->emails->batch->send($emails, ['idempotency_key' => 'welcome-batch-2026-12-18']);
print_r($result);
