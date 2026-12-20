<?php

namespace Legaci\Pagination;

use Legaci\Http\Input;
use Legaci\Validation\Rules\Max;
use Legaci\Validation\Rules\Min;

/**
 * Which slice of a cursor-paginated list a client asked for, from
 * ?cursor=...&per_page=25: no cursor for the first slice, then each
 * response's next_cursor.
 */
final class CursorInput implements Input
{
    public function __construct(
        /** The next_cursor of the previous response; none for the first. */
        public ?string $cursor = null,
        /** Items per page, at most 100. */
        #[Min(1), Max(100)] public int $perPage = 15,
    ) {
    }
}
