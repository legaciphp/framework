<?php

namespace Legaci\Database;

/**
 * Runs plain SQL migration files in file name order, each once, and records
 * them in the "migrations" table. The files come from database/migrations
 * and every module's database/migrations, sorted together, so name them so
 * they sort by date, such as 2026_12_17_090000_create_notes.sql.
 */
class Migrator
{
    /**
     * @param  list<string>  $directories
     */
    public function __construct(protected Connection $db, protected array $directories)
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
        $files = [];

        foreach ($this->directories as $directory) {
            array_push($files, ...(glob(rtrim($directory, '\/').'/*.sql') ?: []));
        }

        usort($files, fn (string $a, string $b) => strcmp(basename($a), basename($b)));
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
