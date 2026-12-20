<?php

namespace Legaci\Webhooks;

use Attribute;

/**
 * Names the event a payload class is sent as:
 *
 *     #[Webhook('invoice.paid')]
 *     final class InvoicePaid
 *     {
 *         public function __construct(public int $invoiceId, public int $amount) {}
 *     }
 *
 * List the class in a module's $webhooks so the OpenAPI document describes it.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Webhook
{
    public function __construct(public string $event)
    {
    }
}
