<?php

namespace Tests\Fixtures\Relations;

use Legaci\Database\Attributes\BelongsTo;

final class Comment
{
    public function __construct(
        public int $id,
        public string $body,
        #[BelongsTo('rel_users')] public Author $user,
    ) {
    }
}
