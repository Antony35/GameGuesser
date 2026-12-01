<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The only class that knows where covers live.
 *
 * Never under public/: a cover file is named after the slug, so serving it
 * directly would put the answer in the network tab. A proxy route serves them.
 */
final readonly class CoverStorage
{
    public function __construct(
        #[Autowire('%app.covers_dir%')] private string $directory,
        private Filesystem $filesystem = new Filesystem(),
        private CoverResizer $resizer = new CoverResizer(),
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

    /**
     * Downloads and admin uploads both land here, so neither can skip the resize.
     */
    public function write(string $filename, string $contents): void
    {
        $this->filesystem->dumpFile($this->path($filename), $this->resizer->shrink($contents));
    }

    public function remove(string $filename): void
    {
        $this->filesystem->remove($this->path($filename));
    }
}
