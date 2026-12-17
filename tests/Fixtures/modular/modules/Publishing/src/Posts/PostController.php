<?php

namespace Publishing\Posts;

use Accounts\Contracts\Directory;
use Legaci\Routing\Attributes\Get;

final class PostController
{
    #[Get('/posts/{id}')]
    public function show(int $id, Directory $directory): array
    {
        return ['id' => $id, 'author' => $directory->displayName(1)];
    }

    #[Get('/renames')]
    public function renames(RenameLog $log): array
    {
        return $log->entries;
    }
}
