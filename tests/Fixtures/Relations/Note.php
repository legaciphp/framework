<?php

namespace Tests\Fixtures\Relations;

use Legaci\Database\Attributes\BelongsTo;
use Legaci\Database\Attributes\BelongsToMany;
use Legaci\Database\Attributes\HasMany;

/**
 * A note with an optional author, its comments newest first, and its tags.
 */
final class Note
{
    /**
     * @param  list<Comment>  $comments
     * @param  list<Tag>  $tags
     */
    public function __construct(
        public int $id,
        public string $title,
        #[BelongsTo('rel_users', foreignKey: 'author_id')] public ?Author $author,
        #[HasMany(Comment::class, 'rel_comments', foreignKey: 'note_id', orderBy: 'id desc')] public array $comments,
        #[BelongsToMany(Tag::class, 'rel_tags', pivot: 'rel_note_tag', foreignPivotKey: 'note_id', relatedPivotKey: 'tag_id')] public array $tags,
    ) {
    }
}
