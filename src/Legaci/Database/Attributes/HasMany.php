<?php

namespace Legaci\Database\Attributes;

use Attribute;
use Legaci\Database\Connection;
use ReflectionParameter;

/**
 * The rows in $table whose foreign key points to this row, as a list of
 * $of objects, ordered by id unless $orderBy says otherwise:
 *
 *     #[HasMany(Comment::class, 'comments', foreignKey: 'note_id')] public array $comments,
 *
 * OpenAPI and the TypeScript client type it as a list of $of.
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class HasMany extends Relation
{
    /**
     * @param  class-string  $of
     * @param  string|null  $orderBy  A column, with "asc" or "desc" after it if needed, such as "created_at desc"
     */
    public function __construct(
        public string $of,
        public string $table,
        public string $foreignKey,
        public string $localKey = 'id',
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
        $keys = $this->column($rows, $this->localKey, $parameter);
        $distinct = $this->distinct($keys);
        $groups = [];

        if ($distinct !== []) {
            $children = $db->select(
                "select * from {$db->quote($this->table)} where {$db->quote($this->foreignKey)} {$this->in(count($distinct))}{$this->order($db, $this->orderBy, $this->table)}",
                $distinct,
            );

            foreach ($db->mapRows($related, $children, $with) as $i => $object) {
                $groups[(string) $children[$i][$this->foreignKey]][] = $object;
            }
        }

        return array_map(fn (mixed $key) => $key === null ? [] : $groups[(string) $key] ?? [], $keys);
    }
}
