<?php

namespace Accounts\Contracts;

final class Directory
{
    public function displayName(int $id): string
    {
        return "user $id";
    }
}
