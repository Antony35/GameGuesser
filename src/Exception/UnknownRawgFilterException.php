<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when an import filter names a genre or a platform RAWG does not know.
 *
 * RAWG answers a bogus filter with 200 OK and `count: 0` — `platforms=pc` looks
 * reasonable but that endpoint only takes ids — so without this check a typo on
 * the console would be indistinguishable from "RAWG has no such game".
 */
final class UnknownRawgFilterException extends \InvalidArgumentException
{
    /** @param list<string> $available */
    public function __construct(
        public readonly string $kind,
        public readonly string $slug,
        public readonly array $available,
    ) {
        // The valid values travel with it: this is read by someone about to
        // retype the command. Worded to need no agreement — "Genre" is masculine
        // and "Plateforme" feminine.
        parent::__construct(\sprintf(
            "%s « %s » : valeur inconnue de RAWG. Valeurs acceptées :\n%s",
            $kind,
            $slug,
            implode(', ', $available),
        ));
    }
}
