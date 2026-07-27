<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Reads and writes game covers in a private directory.
 *
 * Covers never live under public/: their file name is derived from the title and
 * would give the answer away. They are only reachable through the proxy route.
 */
final class CoverStorage
{
    public function __construct(
        #[Autowire('%app.covers_dir%')] private readonly string $directory,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
    }

    public function path(string $filename): string
    {
        return $this->directory.'/'.$filename;
    }

    public function exists(string $filename): bool
    {
        return is_file($this->path($filename));
    }

    public function write(string $filename, string $contents): void
    {
        $this->filesystem->dumpFile($this->path($filename), $contents);
    }

    public function remove(string $filename): void
    {
        $this->filesystem->remove($this->path($filename));
    }
}
