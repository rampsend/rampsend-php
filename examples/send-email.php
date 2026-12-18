<?php

// Send one email. Run: RAMPSEND_API_KEY=rs_… php examples/send-email.php ada@example.com

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Rampsend\Exception\RampsendException;
use Rampsend\Rampsend;

$to = $argv[1] ?? exit("usage: php send-email.php <to>\n");

$rampsend = Rampsend::client(); // reads RAMPSEND_API_KEY

try {
    $email = $rampsend->emails->send([
        'from' => 'Acme <hello@acme.com>',
        'to' => $to,
        'subject' => 'Hello from Rampsend',
        'html' => '<p>It works.</p>',
        'text' => 'It works.',
    ]);
    echo 'Queued ', $email['id'], PHP_EOL;
} catch (RampsendException $e) {
    fwrite(STDERR, sprintf("Failed (%s): %s\n", $e->getErrorCode() ?? 'error', $e->getMessage()));
    exit(1);
}
