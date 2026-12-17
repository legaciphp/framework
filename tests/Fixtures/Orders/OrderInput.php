<?php

namespace Tests\Fixtures\Orders;

use DateTimeImmutable;
use Legaci\Http\Input;
use Legaci\Validation\Rules\Email;
use Legaci\Validation\Rules\Length;
use Legaci\Validation\Rules\ListOf;

final class OrderInput implements Input
{
    public function __construct(
        #[Length(min: 2, max: 50)] public string $name,
        #[Email] public string $email,
        public AddressInput $address,
        #[ListOf(LineItemInput::class)] #[Length(min: 1)] public array $items,
        public Plan $plan = Plan::Free,
        public ?string $note = null,
        public bool $gift = false,
        public ?DateTimeImmutable $deliverOn = null,
        #[ListOf(Priority::class)] public array $flags = [],
    ) {
    }
}
