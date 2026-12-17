<?php

namespace Tests\Fixtures\Orders;

use DateTimeImmutable;
use stdClass;

final class OrderOutput
{
    public function __construct(
        public int $id,
        public Plan $plan,
        public DateTimeImmutable $placedAt,
        public AddressInput $address,
        public array $tags = [],
        public object $meta = new stdClass(),
        private string $internal = 'hidden',
    ) {
    }
}
