<?php

namespace Tests\Fixtures\Relations;

use Legaci\Testing\Factory;

final class CommentFactory extends Factory
{
    protected string $table = 'rel_comments';

    protected function definition(int $n): array
    {
        return [
            'note_id' => fn () => $this->factory(NoteFactory::class)->create()['id'],
            // The note's author comments, unless a test says who.
            'user_id' => fn (array $row) => $this->db->table('rel_notes')->where('id', $row['note_id'])->value('author_id')
                ?? $this->factory(AuthorFactory::class)->create()['id'],
            'body' => "Comment $n",
        ];
    }
}
