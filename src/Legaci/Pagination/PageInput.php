<?php

namespace Legaci\Pagination;

use Legaci\Http\Input;
use Legaci\Validation\Rules\Max;
use Legaci\Validation\Rules\Min;

/**
 * Which page a client asked for, from ?page=2&per_page=25 (or perPage,
 * following config('app.field_case')). Take it alongside an action's own
 * filters: index(ContactFilters $filters, PageInput $page).
 */
final class PageInput implements Input
{
    public function __construct(
        #[Min(1)] public int $page = 1,
        /** Items per page, at most 100. */
        #[Min(1), Max(100)] public int $perPage = 15,
    ) {
    }
}
