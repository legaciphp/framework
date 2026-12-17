<?php

namespace Tests\Fixtures\Orders;

use Legaci\Http\Input;
use Legaci\Validation\Rules\Pattern;

final class AddressInput implements Input
{
    public function __construct(
        #[Pattern('/^[A-Z0-9 ]{5,8}$/')] public string $postcode,
        public string $country = 'GB',
    ) {
    }
}
