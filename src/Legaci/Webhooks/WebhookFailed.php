<?php

namespace Legaci\Webhooks;

/**
 * Dispatched when a webhook fails its last try. The delivery is in the
 * failed jobs table, so `legaci queue:retry` can send it again.
 */
final class WebhookFailed
{
    public function __construct(public string $url, public string $id, public string $event, public string $reason)
    {
    }
}
