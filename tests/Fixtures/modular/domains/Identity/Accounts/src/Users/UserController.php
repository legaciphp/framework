<?php

namespace Accounts\Users;

use Accounts\Events\UserRenamed;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;
use Psr\EventDispatcher\EventDispatcherInterface;

final class UserController
{
    #[Get('/users/{id}')]
    public function show(int $id): array
    {
        return ['id' => $id];
    }

    #[Post('/users/{id}/rename/{name}')]
    public function rename(int $id, string $name, EventDispatcherInterface $events): void
    {
        $events->dispatch(new UserRenamed($id, $name));
    }
}
