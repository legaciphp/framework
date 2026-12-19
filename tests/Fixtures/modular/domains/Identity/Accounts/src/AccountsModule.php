<?php

namespace Accounts;

use Legaci\Modules\Module;

final class AccountsModule extends Module
{
    protected string $prefix = '/accounts';

    protected array $seeders = [Seeders\AccountsSeeder::class];
}
