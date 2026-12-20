<?php

namespace Publishing;

use Accounts\AccountsModule;
use Accounts\Events\UserRenamed;
use Legaci\Modules\Module;
use Publishing\Posts\CanPublish;
use Publishing\Posts\PostPublished;
use Publishing\Posts\RecordRename;
use Publishing\Posts\RenameLog;

final class PublishingModule extends Module
{
    protected string $prefix = '/publishing';

    protected array $dependsOn = [AccountsModule::class];

    protected array $listen = [UserRenamed::class => [RecordRename::class]];

    protected array $abilities = ['posts.publish' => CanPublish::class];

    protected array $seeders = [Seeders\PublishingSeeder::class];

    protected array $webhooks = [PostPublished::class];

    public function register(): void
    {
        $this->app->singleton(RenameLog::class);
    }
}
