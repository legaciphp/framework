<?php

namespace Publishing\Seeders;

use Legaci\Database\Connection;

final class PublishingSeeder
{
    public function run(Connection $db): void
    {
        $db->insert('seeded', ['module' => 'Publishing']);
    }
}
