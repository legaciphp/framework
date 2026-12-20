<?php

namespace Legaci\Storage;

use Closure;
use Legaci\Config\Repository;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Legaci\Tenancy\Tenancy;
use LogicException;

/**
 * The disks in config/storage.php, built on first use:
 *
 *     'default' => 'local',
 *     'disks' => [
 *         'local' => ['driver' => 'local', 'root' => storage_path('app')],
 *         's3' => ['adapter' => fn () => new AwsS3V3Adapter($client, 'my-bucket'), 'url' => 'https://cdn.example.com'],
 *     ],
 *
 * A "local" disk keeps files under its root. Any other disk gives a closure
 * that returns a Flysystem adapter, so S3, Google Cloud Storage, SFTP, and
 * the rest work once their Flysystem package is installed.
 */
final class Storage
{
    /** @var array<string, Disk> */
    private array $disks = [];

    public function __construct(private Repository $config, private string $defaultRoot, private ?Tenancy $tenancy = null)
    {
    }

    public function disk(?string $name = null): Disk
    {
        $name ??= (string) $this->config->get('storage.default', 'local');

        return $this->disks[$name] ??= $this->build($name);
    }

    private function build(string $name): Disk
    {
        $config = $this->config->get("storage.disks.$name") ?? ($name === 'local' ? ['driver' => 'local', 'root' => $this->defaultRoot] : null);

        $adapter = match (true) {
            $config === null => throw new LogicException("Storage disk [$name] isn't configured in config/storage.php."),
            ($config['driver'] ?? null) === 'local' => new LocalFilesystemAdapter($config['root'] ?? $this->defaultRoot),
            ($config['adapter'] ?? null) instanceof Closure => ($config['adapter'])(),
            default => throw new LogicException("Storage disk [$name] needs \"driver\" => \"local\" or an \"adapter\" closure that returns a Flysystem adapter."),
        };

        if (! $adapter instanceof FilesystemAdapter) {
            throw new LogicException("Storage disk [$name]'s adapter closure must return a League\\Flysystem\\FilesystemAdapter.");
        }

        return new Disk(new Filesystem($adapter), $config['url'] ?? null, $this->tenancy);
    }
}
