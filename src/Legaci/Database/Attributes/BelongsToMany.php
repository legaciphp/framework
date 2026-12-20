<?php

namespace Legaci\Database\Attributes;

use Attribute;
use Legaci\Database\Connection;
use ReflectionParameter;

/**
 * The rows in $table linked to this row through the $pivot table, as a
 * list of $of objects, ordered by id unless $orderBy says otherwise:
 *
 *     #[BelongsToMany(Tag::class, 'tags', pivot: 'note_tag', foreignPivotKey: 'note_id', relatedPivotKey: 'tag_id')]
 *     public array $tags,
 *
 * OpenAPI and the TypeScript client type it as a list of $of.
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class BelongsToMany extends Relation
{
    /** The column each related row carries its parent's key in, so it can be grouped. */
    private const PARENT = 'legaci_pivot_parent';

    /**
     * @param  class-string  $of
     * @param  string  $foreignPivotKey  The pivot column holding this row's key
     * @param  string  $relatedPivotKey  The pivot column holding the related row's key
     * @param  string|null  $orderBy  A column of $table, with "asc" or "desc" after it if needed
     */
    public function __construct(
        public string $of,
        public string $table,
        public string $pivot,
        public string $foreignPivotKey,
        public string $relatedPivotKey,
        public string $parentKey = 'id',
        public string $relatedKey = 'id',
        public ?string $orderBy = 'id',
    ) {
    }

    public function related(ReflectionParameter $parameter): string
    {
        return $this->of;
    }

    public function listOf(): string
    {
        return $this->of;
    }

    public function load(Connection $db, array $rows, ReflectionParameter $parameter, string $related, array $with = []): array
    {
        $keys = $this->column($rows, $this->parentKey, $parameter);
        $distinct = $this->distinct($keys);
        $groups = [];

        if ($distinct !== []) {
            $linked = $db->select(
                sprintf(
                    'select %1$s.*, %2$s.%3$s as %4$s from %5$s %1$s join %6$s %2$s on %2$s.%7$s = %1$s.%8$s where %2$s.%3$s %9$s%10$s',
                    $db->quote('legaci_related'),
                    $db->quote('legaci_pivot'),
                    $db->quote($this->foreignPivotKey),
                    $db->quote(self::PARENT),
                    $db->quote($this->table),
                    $db->quote($this->pivot),
                    $db->quote($this->relatedPivotKey),
                    $db->quote($this->relatedKey),
                    $this->in(count($distinct)),
                    $this->order($db, $this->orderBy, 'legaci_related'),
                ),
                $distinct,
            );

            foreach ($db->mapRows($related, $linked, $with) as $i => $object) {
                $groups[(string) $linked[$i][self::PARENT]][] = $object;
            }
        }

        return array_map(fn (mixed $key) => $key === null ? [] : $groups[(string) $key] ?? [], $keys);
    }
}
