<?php

namespace App\Notes;

use Legaci\Http\Input;

final class CreateNoteInput implements Input
{
    public function __construct(public string $noteTitle, public bool $isPinned = false)
    {
    }
}
