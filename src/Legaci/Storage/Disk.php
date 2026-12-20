<?php

namespace Legaci\Storage;

use League\Flysystem\FilesystemOperator;
use LogicException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * One place files are kept, local or remote, through Flysystem. Type-hint
 * Disk for the default disk, or ask Storage for another by name:
 *
 *     $path = $disk->putFile('avatars', $input->avatar);   // "avatars/3f9c…e1.png"
 *     $disk->url($path);                                   // with the disk's url set
 *
 * filesystem() gives the Flysystem operator for anything else, such as
 * listing a directory or moving a file.
 */
final class Disk
{
    public function __construct(private FilesystemOperator $filesystem, private ?string $url = null)
    {
    }

    /**
     * @param  string|resource  $contents
     */
    public function put(string $path, mixed $contents): void
    {
        // @phpstan-ignore argument.type (only a closed resource gets past is_resource(), and writing one fails either way)
        is_resource($contents) ? $this->filesystem->writeStream($path, $contents) : $this->filesystem->write($path, $contents);
    }

    /**
     * Store an upload in $directory under a random name, and return its
     * path. The extension comes from the file's bytes, never from its
     * client name, so "shell.php" holding a PNG is stored as ".png", and a
     * browser Blob named "blob" still gets one. Pass $name to choose the
     * file name.
     */
    public function putFile(string $directory, UploadedFile $file, ?string $name = null): string
    {
        $extension = $file->guessExtension();
        $name ??= bin2hex(random_bytes(20)).($extension === null ? '' : ".$extension");
        $path = ltrim(rtrim($directory, '/').'/'.$name, '/');

        $stream = fopen($file->getPathname(), 'rb');

        try {
            $this->filesystem->writeStream($path, $stream);
        } finally {
            is_resource($stream) && fclose($stream);
        }

        return $path;
    }

    public function get(string $path): string
    {
        return $this->filesystem->read($path);
    }

    /**
     * @return resource
     */
    public function readStream(string $path): mixed
    {
        return $this->filesystem->readStream($path);
    }

    public function exists(string $path): bool
    {
        return $this->filesystem->fileExists($path);
    }

    public function delete(string $path): void
    {
        $this->filesystem->delete($path);
    }

    public function size(string $path): int
    {
        return $this->filesystem->fileSize($path);
    }

    /**
     * The public URL of a file, for a disk whose files are served at its url.
     */
    public function url(string $path): string
    {
        if ($this->url === null) {
            throw new LogicException('This disk has no url; set one in config/storage.php to link to its files.');
        }

        return rtrim($this->url, '/').'/'.implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    }

    public function filesystem(): FilesystemOperator
    {
        return $this->filesystem;
    }
}
