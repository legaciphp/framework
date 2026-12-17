<?php

namespace Tests\Fixtures\Orders;

use DateTimeImmutable;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;

final class OrderController
{
    /**
     * Place an order for one or more items, paid
     * when it ships.
     *
     * Prices come from the catalogue, not the request.
     */
    #[Post('/orders', name: 'orders.store', status: 201)]
    public function store(OrderInput $order): OrderOutput
    {
        return new OrderOutput(7, $order->plan, new DateTimeImmutable('2026-12-17T09:30:00+00:00'), $order->address);
    }

    #[Get('/orders')]
    public function search(SearchInput $search): array
    {
        return ['page' => $search->page, 'plan' => $search->plan];
    }
}
