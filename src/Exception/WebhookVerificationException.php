<?php

declare(strict_types=1);

namespace Rampsend\Exception;

/** A webhook delivery failed verification: treat the request as untrusted and answer 400. */
class WebhookVerificationException extends RampsendException
{
}
