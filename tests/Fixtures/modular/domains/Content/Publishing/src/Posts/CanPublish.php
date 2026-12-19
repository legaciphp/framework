<?php

namespace Publishing\Posts;

final class CanPublish
{
    public function __invoke(int $id): bool
    {
        return $id !== 13;
    }
}
