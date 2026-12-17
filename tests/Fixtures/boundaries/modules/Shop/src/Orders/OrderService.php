<?php

namespace Shop\Orders;

use Billing\BillingModule;
use Billing\Contracts\Invoices;
use Billing\Events\InvoicePaid;
use Billing\Invoices\InvoiceRepository as Repo;
use Billing\{Contracts\Payments, Events\Refunded};
use Kernel\Money\Money;

final class OrderService
{
    public function place(): void
    {
        $total = 1;
        $apply = function () use ($total) {
            return $total;
        };

        new \Billing\Invoices\Draft();
        new Orders\Basket();
    }
}
