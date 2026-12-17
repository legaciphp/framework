<?php

namespace Legaci\Database;

/**
 * Runs plain SQL migration files from database/migrations in file name
 * order, each once, and records them in the "migrations" table. Name files
 * so they sort by date, such as 2026_12_17_090000_create_notes.sql.
 */
class Migrator
{
    public function __construct(protected Connection $db, protected string $directory)
    {
    }

    /**
     * @return list<string> The migrations that ran, by file name
     */
    public function run(): array
    {
        $config = $this->db->getConfig();

        if ($config['driver'] === 'sqlite' && $config['database'] !== ':memory:' && ! is_file($config['database'])) {
            touch($config['database']);
        }

        $this->db->pdo()->exec('create table if not exists migrations (name varchar(255) primary key, ran_at varchar(32) not null)');

        $ran = array_column($this->db->select('select name from migrations'), 'name');
        $files = glob(rtrim($this->directory, '\/').'/*.sql') ?: [];
        sort($files);
        $migrated = [];

        foreach ($files as $file) {
            $name = basename($file, '.sql');

            if (in_array($name, $ran, true)) {
                continue;
            }

            $this->db->transaction(function (Connection $db) use ($file, $name) {
                $db->pdo()->exec(file_get_contents($file));
                $db->insert('migrations', ['name' => $name, 'ran_at' => gmdate('Y-m-d H:i:s')]);
            });

            $migrated[] = $name;
        }

        return $migrated;
    }
}
