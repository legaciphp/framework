<?php

namespace Legaci\Pagination;

/**
 * One page of a list, returned from an action as its output. Name the item
 * type with #[ListOf] on the action, so OpenAPI and the TypeScript client
 * type the items:
 *
 *     #[Get('/contacts')]
 *     #[ListOf(ContactRow::class)]
 *     public function index(PageInput $page): Page
 *     {
 *         return $this->db->fetchPage(ContactRow::class, 'select * from contacts order by name', [], $page->page, $page->perPage);
 *     }
 *
 * @template T
 */
final class Page
{
    /**
     * @param  list<T>  $data
     */
    public function __construct(
        public readonly array $data,
        public readonly PageMeta $meta,
    ) {
    }

    /**
     * The page numbered $page, of $perPage items, in a list of $total.
     *
     * @template I
     *
     * @param  array<I>  $items  The page's items
     * @return self<I>
     */
    public static function of(array $items, int $total, int $page, int $perPage): self
    {
        $offset = ($page - 1) * $perPage;
        $count = count($items);

        return new self(array_values($items), new PageMeta(
            currentPage: $page,
            lastPage: max(1, (int) ceil($total / $perPage)),
            perPage: $perPage,
            total: $total,
            from: $count === 0 ? null : $offset + 1,
            to: $count === 0 ? null : $offset + $count,
        ));
    }

    /**
     * The same page with each item replaced by $callback's result.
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
