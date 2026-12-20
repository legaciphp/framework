<?php

namespace Legaci\Pagination;

/**
 * A slice of a long or changing list, read after a cursor instead of by
 * page number, so later slices stay as fast as the first and rows added
 * meanwhile don't shift or repeat items. Name the item type with #[ListOf]:
 *
 *     #[Get('/events')]
 *     #[ListOf(Event::class)]
 *     public function index(CursorInput $page): CursorPage
 *     {
 *         return $this->db->table('events')->orderBy('id', 'desc')->cursorPage($page->cursor, $page->perPage, Event::class);
 *     }
 *
 * @template T
 */
final class CursorPage
{
    /**
     * @param  list<T>  $data
     */
    public function __construct(
        public readonly array $data,
        public readonly CursorMeta $meta,
    ) {
    }

    /**
     * @template I
     *
     * @param  array<I>  $items  The slice's items
     * @param  string|null  $nextCursor  The cursor for the next slice, or null at the end
     * @return self<I>
     */
    public static function of(array $items, ?string $nextCursor, int $perPage): self
    {
        return new self(array_values($items), new CursorMeta($perPage, $nextCursor));
    }

    /**
     * The same slice with each item replaced by $callback's result.
     *
     * @template U
     *
     * @param  callable(T): U  $callback
     * @return self<U>
     */
    public function map(callable $callback): self
    {
        return new self(array_map($callback, $this->data), $this->meta);
    }
}
