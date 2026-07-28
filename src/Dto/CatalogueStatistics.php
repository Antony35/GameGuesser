<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * What the catalogue looks like, for the admin dashboard.
 *
 * A DTO rather than an associative array because the template reads it: an array
 * key typed wrong renders an empty string, a property typed wrong is a Twig
 * error the first time the page is opened.
 */
final class CatalogueStatistics
{
    /**
     * Readonly per property rather than a readonly class: PHP forbids a hooked
     * property inside one, and $withoutCover below is a hook.
     */
    public function __construct(
        public readonly int $total,
        /** Games owning a cover, hence reachable by GameRepository::pickRandom(). */
        public readonly int $playable,
    ) {
    }

    /**
     * Games excluded from the draw for want of a cover.
     *
     * Derived, so a virtual property: storing it would be a third number to keep
     * in step with the two above.
     */
    public int $withoutCover {
        get => $this->total - $this->playable;
    }
}
