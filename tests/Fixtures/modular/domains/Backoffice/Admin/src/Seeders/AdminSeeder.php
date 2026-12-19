<?php

namespace Admin\Seeders;

use Legaci\Database\Connection;

final class AdminSeeder
{
    public function run(Connection $db): void
    {
        $db->insert('seeded', ['module' => 'Admin']);
    }
}
