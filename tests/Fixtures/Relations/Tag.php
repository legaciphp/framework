<?php

namespace Tests\Fixtures\Relations;

final class Tag
{
    public function __construct(public int $id, public string $name)
    {
    }
}
