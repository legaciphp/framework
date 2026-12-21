<?php

namespace Legaci\Database;

use Attribute;
use InvalidArgumentException;

/**
 * Marks an Input field as a filter that Query::filter() applies, when the
 * client sends it:
 *
 *     final class NoteQuery implements Input
 *     {
 *         public function __construct(
 *             #[Filter] public ?Status $status = null,                          // status = ?
 *             #[Filter, ListOf(Status::class)] public array $tags = [],         // tags in (...)
 *             #[Filter(op: 'contains')] public ?string $title = null,           // title contains, any case
 *             #[Filter('created_at', op: '>=')] public ?DateTimeImmutable $since = null,
 *         ) {}
 *     }
 *
 * The column is the field's snake_case name unless given. A null field, or
 * an empty list, filters nothing. A list matches any of its values with
 * "=", and none of them with "!=".
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class Filter
{
    public const OPERATORS = ['=', '!=', '<', '<=', '>', '>=', 'contains', 'starts_with'];

    public function __construct(public ?string $column = null, public string $op = '=')
    {
        if (! in_array($op, self::OPERATORS, true)) {
            throw new InvalidArgumentException("Filter op [$op] must be one of: ".implode(', ', self::OPERATORS).'.');
        }
    }

    /**
     * What the filter does, for the OpenAPI document; null for plain equality.
     */
    public function describe(bool $list): ?string
    {
        if ($this->op === '=') {
            return $list ? 'Matches any of these values.' : null;
        }

        return [
            '!=' => $list ? 'Matches none of these values.' : 'Matches anything but this value.',
            '<' => 'Matches values below this.',
            '<=' => 'Matches values up to and including this.',
            '>' => 'Matches values above this.',
            '>=' => 'Matches values from this on.',
            'contains' => 'Matches values that contain this text, in any case.',
            'starts_with' => 'Matches values that start with this text, in any case.',
        ][$this->op] ?? null;
    }
}
