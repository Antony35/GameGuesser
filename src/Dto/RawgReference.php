<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * One entry of a RAWG reference list: a genre or a platform.
 *
 * The two lists have the same shape and are used the same way — fill a <select>
 * in the import form, and turn the slug an admin typed on the console into
 * something the API accepts. One type covers both.
 *
 * The distinction the class exists to carry: RAWG accepts a slug *or* an id for
 * `genres`, but only an id for `platforms` — `platforms=pc` answers 200 with
 * zero result, which would look like "no game matched" rather than "wrong
 * filter". Holding both lets the caller send whichever the endpoint understands.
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
