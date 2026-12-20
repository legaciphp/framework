<?php

namespace Tests\Fixtures\Relations;

use Legaci\Testing\Factory;

final class AuthorFactory extends Factory
{
    protected string $table = 'rel_users';

    protected function definition(int $n): array
    {
        return ['name' => "Author $n"];
    }
}
