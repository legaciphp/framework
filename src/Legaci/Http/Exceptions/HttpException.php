<?php

namespace Legaci\Http\Exceptions;

use RuntimeException;

/**
 * An exception that maps to an HTTP status, thrown by abort(404) and by the
 * router when no route matches.
 */
class HttpException extends RuntimeException
{
    public function __construct(
        protected int $statusCode,
        string $message = '',
        protected array $headers = [],
    ) {
        parent::__construct($message, $statusCode);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }
}
