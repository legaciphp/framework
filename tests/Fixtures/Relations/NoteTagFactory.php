<?php

namespace Tests\Fixtures\Relations;

use Legaci\Testing\Factory;

final class NoteTagFactory extends Factory
{
    protected string $table = 'rel_note_tag';

    protected ?string $key = null;

    protected function definition(int $n): array
    {
        return [
            'note_id' => fn () => $this->factory(NoteFactory::class)->create()['id'],
            'tag_id' => fn () => $this->db->insert('rel_tags', ['name' => "tag$n"]),
        ];
    }
}
