<?php

// A webhook endpoint. Serve it with: RAMPSEND_WEBHOOK_SECRET=whsec_… php -S localhost:8000 examples/webhook-verify.php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Rampsend\Exception\WebhookVerificationException;
use Rampsend\Webhook;

$secret = getenv('RAMPSEND_WEBHOOK_SECRET') ?: exit("Set RAMPSEND_WEBHOOK_SECRET\n");

try {
    // The raw body, exactly as received: never a decoded array.
    $event = Webhook::verify((string) file_get_contents('php://input'), getallheaders(), $secret);
} catch (WebhookVerificationException) {
    http_response_code(400);
    exit;
}

switch ($event['type'] ?? '') {
    case 'email.bounced':
        // e.g. mark the address in your own database
        break;
    default:
        break;
}

http_response_code(204);
