<?php

namespace Publishing\Posts;

use Legaci\Webhooks\Webhook;

#[Webhook('post.published')]
final class PostPublished
{
    public function __construct(public int $postId)
    {
    }
}
