<?php

namespace Legaci\Http\Exceptions;

/**
 * The request said it sent JSON, but its body isn't a JSON object or array.
 * Rendered as 400; catch it by class in a custom Handler to reword it.
 */
class MalformedJsonException extends HttpException
{
    public function __construct()
    {
        parent::__construct(400, 'The request body must be a valid JSON object or array.');
    }
}
