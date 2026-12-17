<?php

namespace Tests\Fixtures\Orders;

use Legaci\Http\Input;
use Legaci\Validation\Rules\Min;

final class SearchInput implements Input
{
    public function __construct(
        #[Min(1)] public int $page = 1,
        public ?Plan $plan = null,
    ) {
    }
}
