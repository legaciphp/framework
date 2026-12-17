<?php

namespace Legaci\Http\Exceptions;

/**
 * No route matches the request's path. Rendered as 404; it is a separate
 * class so a custom Handler can tell it apart from an abort(404) for a
 * missing record.
 */
class NoMatchingRouteException extends HttpException
{
    public function __construct()
    {
        parent::__construct(404, 'Not Found');
    }
}
