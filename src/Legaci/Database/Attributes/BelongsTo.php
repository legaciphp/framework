<?php

namespace Legaci\Database\Attributes;

use Attribute;
use Legaci\Database\Connection;
use Legaci\Http\FieldNames;
use LogicException;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * The row in $table that this row's foreign key points to, as an object of
 * the parameter's type:
 *
 *     #[BelongsTo('users', foreignKey: 'user_id')] public User $author,
 *
 * The foreign key defaults to the parameter's name in snake case with
 * "_id", so `public User $user` reads user_id. Make the parameter nullable
 * when the key may be null.
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class BelongsTo extends Relation
{
    public function __construct(
        public string $table,
        public ?string $foreignKey = null,
        public string $ownerKey = 'id',
    ) {
    }

    public function related(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();

        if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
            $class = $parameter->getDeclaringClass()?->getName();

            throw new LogicException("#[BelongsTo] parameter [$class::\${$parameter->getName()}] must be typed as the class to build, such as User.");
        }

        /** @var class-string */
        return $type->getName();
    }

    public function load(Connection $db, array $rows, ReflectionParameter $parameter, string $related, array $with = []): array
    {
        $keys = $this->column($rows, $this->foreignKey ?? FieldNames::snake($parameter->getName()).'_id', $parameter);
        $distinct = $this->distinct($keys);
        $found = [];

        if ($distinct !== []) {
            $owners = $db->select("select * from {$db->quote($this->table)} where {$db->quote($this->ownerKey)} {$this->in(count($distinct))}", $distinct);

            foreach ($db->mapRows($related, $owners, $with) as $i => $object) {
                $found[(string) $owners[$i][$this->ownerKey]] = $object;
            }
        }

        return array_map(fn (mixed $key) => $key === null ? null : $found[(string) $key] ?? null, $keys);
    }
}
