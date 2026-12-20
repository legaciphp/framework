<?php

namespace Legaci\Database;

use LogicException;
use Throwable;

/**
 * Runs plain SQL migration files in file name order, each once, and records
 * them in the "migrations" table. The files come from database/migrations
 * and every module's database/migrations, sorted together, so name them so
 * they sort by date, such as 2026_12_17_090000_create_notes.sql.
 *
 * A line reading "-- down" splits a file: the SQL above it migrates, and
 * the SQL below it undoes that, for rollback(). Each run() is one batch,
 * and rollback() undoes whole batches, newest file first.
 *
 * SQL that differs between databases, such as an auto-increment key, goes
 * in a file for each: create_notes.pgsql.sql or create_notes.mysql.sql
 * replaces create_notes.sql on that driver. All of them are one migration.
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
        $this->prepare();

        $ran = array_column($this->db->select('select name from migrations'), 'name');
        $batch = (int) $this->db->scalar('select max(batch) from migrations') + 1;
        $migrated = [];

        foreach ($this->files() as $name => $file) {
            if (in_array($name, $ran, true)) {
                continue;
            }

            $this->db->transaction(function (Connection $db) use ($file, $name, $batch) {
                $db->pdo()->exec($this->sections($file)[0]);
                $db->insert('migrations', ['name' => $name, 'batch' => $batch, 'ran_at' => gmdate('Y-m-d H:i:s')]);
            });

            $migrated[] = $name;
        }

        return $migrated;
    }

    /**
     * Undo the last $batches runs, newest migration first.
     *
     * @return list<string> The migrations undone, by file name
     */
    public function rollback(int $batches = 1): array
    {
        $this->prepare();

        $last = (int) $this->db->scalar('select max(batch) from migrations');
        $names = array_column($this->db->select('select name from migrations where batch > ? order by name desc', [$last - max(1, $batches)]), 'name');
        $files = $this->files();
        $downs = [];

        // Check every file first, so a rollback never stops halfway.
        foreach ($names as $name) {
            $down = isset($files[$name]) ? $this->sections($files[$name])[1] : throw new LogicException("Migration [$name] ran, but its file is gone, so it can't be rolled back.");
            $downs[$name] = $down ?? throw new LogicException("Migration [$name] has no \"-- down\" section, so it can't be rolled back.");
        }

        foreach ($downs as $name => $down) {
            $this->db->transaction(function (Connection $db) use ($name, $down) {
                $down === '' || $db->pdo()->exec($down);
                $db->execute('delete from migrations where name = ?', [$name]);
            });
        }

        return array_keys($downs);
    }

    /**
     * Create the database file and the migrations table when missing, and
     * add the batch column to a table from before batches.
     */
    protected function prepare(): void
    {
        $config = $this->db->getConfig();

        if ($config['driver'] === 'sqlite' && $config['database'] !== ':memory:' && ! is_file($config['database'])) {
            touch($config['database']);
        }

        $this->db->pdo()->exec('create table if not exists migrations (name varchar(255) primary key, batch integer not null default 1, ran_at varchar(32) not null)');

        try {
            $this->db->select('select batch from migrations where 1 = 0');
        } catch (Throwable) {
            $this->db->pdo()->exec('alter table migrations add column batch integer not null default 1');
        }
    }

    /**
     * @return array<string, string> Every migration's file for this driver, by name, in name order
     */
    protected function files(): array
    {
        $files = [];
        $driverOnly = [];

        foreach ($this->directories as $directory) {
            foreach (glob(rtrim($directory, '\/').'/*.sql') ?: [] as $file) {
                $name = basename($file, '.sql');

                if (preg_match('/^(.+)\.(sqlite|mysql|pgsql)$/', $name, $match)) {
                    $match[2] === $this->db->driver() ? $files[$match[1]] = $file : $driverOnly[$match[1]] = true;
                } elseif (! isset($files[$name]) || ! str_ends_with($files[$name], ".{$this->db->driver()}.sql")) {
                    $files[$name] = $file;
                }
            }
        }

        foreach (array_diff_key($driverOnly, $files) as $name => $_) {
            throw new LogicException("Migration [$name] has files only for other databases; add $name.{$this->db->driver()}.sql or $name.sql.");
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * @return array{string, ?string} The SQL that migrates, and the SQL that undoes it, or null without a "-- down" line
     */
    protected function sections(string $file): array
    {
        $parts = preg_split('/^--\s*down\s*$/mi', (string) file_get_contents($file), 2) ?: [''];

        return [$parts[0], isset($parts[1]) ? trim($parts[1]) : null];
    }
}
