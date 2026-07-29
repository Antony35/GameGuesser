<?php

declare(strict_types=1);

namespace App\Dto;

/** What the catalogue looks like, for the admin dashboard. */
final class CatalogueStatistics
{
    // Readonly per property and not a readonly class: PHP forbids a hooked
    // property inside one, and $withoutCover is a hook.
    public function __construct(
        public readonly int $total,
        /** Games owning a cover, hence reachable by GameRepository::pickRandom(). */
        public readonly int $playable,
    ) {
    }

    public int $withoutCover {
        get => $this->total - $this->playable;
    }
}
