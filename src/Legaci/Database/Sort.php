<?php

namespace Legaci\Database;

use Attribute;
use InvalidArgumentException;
use Legaci\Validation\Rules\Rule;

/**
 * Marks a string Input field as the sort order Query::filter() applies,
 * naming the keys a client may sort by:
 *
 *     #[Sort(['created_at', 'title'])] public string $sort = '-created_at',
 *     #[Sort(['newest' => 'created_at'])] public ?string $sort = null,
 *
 * A key is its own column unless mapped to one. The client sends keys
 * separated by commas, each with "-" in front for descending, such as
 * "-created_at,title"; anything else fails validation with 422. Every
 * order ends with $unique, the id by default, in the last key's direction,
 * so rows that tie keep one order and cursor pages never skip or repeat.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class Sort implements Rule
{
    /** @var array<string, string> Each key the client may send, and its column. */
    public readonly array $columns;

    /**
     * @param  array<int|string, string>  $keys  Keys, or key => column
     * @param  string|null  $unique  A column no two rows share, or null when the keys already order every row
     */
    public function __construct(array $keys, public ?string $unique = 'id', public ?string $message = null)
    {
        $columns = [];

        foreach ($keys as $key => $column) {
            $columns[is_int($key) ? $column : $key] = $column;
        }

        foreach (array_keys($columns) as $key) {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $key)) {
                throw new InvalidArgumentException("Sort key [$key] may hold only letters, digits, underscores, and dots.");
            }
        }

        if ($columns === []) {
            throw new InvalidArgumentException('#[Sort] needs at least one key.');
        }

        $this->columns = $columns;
    }

    public function validate(mixed $value): ?string
    {
        $seen = [];

        foreach (explode(',', (string) $value) as $part) {
            $key = ltrim($part, '-');

            if (! isset($this->columns[$key]) || strlen($part) - strlen($key) > 1 || isset($seen[$key])) {
                return $this->message ?? 'Sort by '.$this->list().', with - in front for descending; separate several with commas.';
            }

            $seen[$key] = true;
        }

        return null;
    }

    /**
     * The columns and directions $value names, then the unique column.
     *
     * @return list<array{string, 'asc'|'desc'}>
     */
    public function orders(string $value): array
    {
        $orders = [];

        foreach (explode(',', $value) as $part) {
            $orders[] = [$this->columns[ltrim($part, '-')], str_starts_with($part, '-') ? 'desc' : 'asc'];
        }

        if ($this->unique !== null && ! in_array($this->unique, array_column($orders, 0), true)) {
            $orders[] = [$this->unique, $orders[count($orders) - 1][1]];
        }

        return $orders;
    }

    /**
     * The same rule as a regular expression, for the OpenAPI document.
     */
    public function pattern(): string
    {
        $key = '-?('.implode('|', array_map(fn (string $key) => preg_quote($key, null), array_keys($this->columns))).')';

        return "^$key(,$key)*$";
    }

    private function list(): string
    {
        $keys = array_keys($this->columns);
        $last = array_pop($keys);

        return $keys === [] ? $last : implode(', ', $keys).' or '.$last;
    }
}
