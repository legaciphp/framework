<?php

namespace Legaci\Http\Exceptions;

/**
 * An error with its own problem type (RFC 9457), for failures a client
 * should tell apart by more than the status code:
 *
 *     throw new Problem(409, 'https://example.com/problems/seat-taken', 'The seat is taken.',
 *         detail: "Seat 14C was booked a moment ago.", extensions: ['seat' => '14C']);
 *
 * $type is a URI that names the kind of problem, ideally to a page that
 * explains it; $title is the same for every problem of that type, and
 * $detail and $extensions describe this occurrence. Extension members sit
 * beside type, title, status, and detail in the response.
 */
class Problem extends HttpException
{
    /**
     * @param  array<string, mixed>  $extensions
     */
    public function __construct(
        int $status,
        public readonly string $type,
        public readonly string $title,
        string $detail = '',
        public readonly array $extensions = [],
        array $headers = [],
    ) {
        parent::__construct($status, $detail, $headers);
    }
}
