<?php

namespace Tests\Fixtures\Orders;

use Legaci\Http\Input;
use Legaci\Validation\Rules\Max;
use Legaci\Validation\Rules\Min;

final class LineItemInput implements Input
{
    public function __construct(
        public string $sku,
        #[Min(1)] #[Max(99)] public int $quantity,
    ) {
    }
}
