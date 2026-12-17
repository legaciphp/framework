<?php

namespace Legaci\Validation;

use Legaci\Http\Exceptions\HttpException;

/**
 * Invalid input, rendered as a 422 response with errors keyed by field path,
 * such as "email" or "address.postcode" or "items.0.quantity".
 */
class ValidationException extends HttpException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(422, 'The given data was invalid.');
    }
}
