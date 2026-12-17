<?php

namespace Publishing\Posts;

use Accounts\Events\UserRenamed;

final class RecordRename
{
    public function __construct(private RenameLog $log)
    {
    }

    public function __invoke(UserRenamed $event): void
    {
        $this->log->entries[] = "{$event->id}:{$event->name}";
    }
}
