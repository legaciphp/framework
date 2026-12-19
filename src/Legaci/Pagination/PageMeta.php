<?php

namespace Legaci\Pagination;

/**
 * Where a page sits in its list. Pages count from 1; from and to are the
 * positions of the page's first and last items, or null when it's empty,
 * as a page past the end is.
 */
final class PageMeta
{
    public function __construct(
        public readonly int $currentPage,
        public readonly int $lastPage,
        public readonly int $perPage,
        public readonly int $total,
        public readonly ?int $from,
        public readonly ?int $to,
    ) {
    }
}
