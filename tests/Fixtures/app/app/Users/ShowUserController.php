<?php

namespace App\Users;

use Legaci\Routing\Attributes\Get;

final class ShowUserController
{
    #[Get('/users/{id}', name: 'users.show', where: ['id' => '[0-9]+'])]
    #[Get('/me', name: 'users.me')]
    public function __invoke(int $id = 1): array
    {
        return ['id' => $id];
    }
}
