<?php

namespace Accounts\Events;

final class UserRenamed
{
    public function __construct(public int $id, public string $name)
    {
    }
}
