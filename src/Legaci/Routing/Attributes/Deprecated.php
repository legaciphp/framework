<?php

namespace Legaci\Routing\Attributes;

use Attribute;
use Legaci\Routing\Route;

/**
 * Marks a route, or every route in a controller, as on its way out:
 *
 *     #[Get('/notes/search')]
 *     #[Deprecated(since: '2026-12-21', sunset: '2027-06-30', link: 'https://example.com/changes')]
 *
 * Its responses carry the Deprecation (RFC 9745) and Sunset (RFC 8594)
 * headers, and a Link to $link. The OpenAPI document marks the operation
 * deprecated, the TypeScript client marks its method @deprecated, and
 * `legaci openapi:diff` accepts removing it once $sunset has passed.
 *
 * Import this class: PHP 8.4's own #[\Deprecated] only warns PHP callers.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class Deprecated
{
    /**
     * @param  string  $since  The date it was deprecated, as YYYY-MM-DD
     * @param  string|null  $sunset  The date it goes away, as YYYY-MM-DD
     * @param  string|null  $link  A page that says what to use instead
     */
    public function __construct(public string $since, public ?string $sunset = null, public ?string $link = null)
    {
        Route::deprecation($since, $sunset, $link);
    }
}
