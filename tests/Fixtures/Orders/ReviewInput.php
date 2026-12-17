<?php

namespace Tests\Fixtures\Orders;

use Legaci\Http\Input;
use Legaci\Validation\Rules\Email;
use Legaci\Validation\Rules\Length;
use Legaci\Validation\Rules\Required;
use Legaci\Validation\Rules\Trim;
use Legaci\Validation\Rules\WrongType;

final class ReviewInput implements Input
{
    public function __construct(
        #[Trim, Required(message: 'Write something first.'), WrongType(message: 'Send it as text.'), Length(min: 2, max: 10, message: 'Between 2 and 10 characters, please.')]
        public string $body,
        #[Trim] public ?string $title = null,
        #[Required(message: 'Pick a rating.')] public int $rating = 5,
        #[Email(message: 'That email looks wrong.')] public ?string $email = null,
    ) {
    }
}
