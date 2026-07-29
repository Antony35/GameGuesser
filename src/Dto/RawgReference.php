<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * One entry of a RAWG reference list: a genre or a platform.
 *
 * Carries both the id and the slug because RAWG accepts either for `genres` but
 * only an id for `platforms` — `platforms=pc` answers 200 with zero result,
 * which reads as "no game matched" rather than "wrong filter".
 */
final readonly class RawgReference
{
    public function __construct(
        public int $id,
        public string $slug,
        public string $name,
    ) {
    }
}
