<?php

namespace Admin;

use Legaci\Modules\Module;
use Publishing\PublishingModule;

/** Sorts before Publishing by name but depends on it, so it seeds after it. */
final class AdminModule extends Module
{
    protected array $dependsOn = [PublishingModule::class];

    protected array $seeders = [Seeders\AdminSeeder::class];
}
