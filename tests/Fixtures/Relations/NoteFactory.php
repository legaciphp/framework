<?php

namespace Tests\Fixtures\Relations;

use Legaci\Testing\Factory;

final class NoteFactory extends Factory
{
    protected string $table = 'rel_notes';

    protected function definition(int $n): array
    {
        return [
            'title' => "Note $n",
            'author_id' => fn () => $this->factory(AuthorFactory::class)->create()['id'],
        ];
    }

    public function anonymous(): static
    {
        return $this->state(['author_id' => null]);
    }
}
