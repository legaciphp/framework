<?php

namespace Tests\Fixtures\Relations;

final class Author
{
    public function __construct(public int $id, public string $name)
    {
    }
}
