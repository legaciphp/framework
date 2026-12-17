<?php

namespace App\Notes;

use Legaci\Routing\Attributes\Post;

final class NoteController
{
    #[Post('/notes', status: 201)]
    public function store(CreateNoteInput $note): CreateNoteInput
    {
        return $note;
    }
}
