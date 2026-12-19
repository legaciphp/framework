<?php

namespace Legaci\Routing;

/**
 * The API version of the current request's route. Type-hint it in an
 * action that most versions share, to vary a small difference:
 *
 *     return $version->atLeast('v2') ? $note : NoteV1::from($note);
 */
final class ApiVersion
{
    /**
     * @param  list<string>  $all  Every version, oldest first
     */
    public function __construct(public readonly string $name, private array $all)
    {
    }

    public function atLeast(string $version): bool
    {
        return array_search($this->name, $this->all, true) >= array_search($version, $this->all, true);
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
