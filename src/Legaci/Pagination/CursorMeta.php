<?php

namespace Legaci\Pagination;

/**
 * Where a cursor page leads: send nextCursor as ?cursor= for the next
 * slice. It's null on the last one.
 */
final class CursorMeta
{
    public function __construct(
        public readonly int $perPage,
        public readonly ?string $nextCursor,
    ) {
    }
}
