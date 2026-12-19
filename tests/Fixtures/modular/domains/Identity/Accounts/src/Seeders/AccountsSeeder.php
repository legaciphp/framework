<?php

namespace Accounts\Seeders;

use Legaci\Database\Connection;

final class AccountsSeeder
{
    public function run(Connection $db): void
    {
        $db->insert('seeded', ['module' => 'Accounts']);
    }
}
