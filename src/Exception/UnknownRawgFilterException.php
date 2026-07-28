<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when an import filter names a genre or a platform RAWG does not know.
 *
 * This exception exists because of a trap worth stating: RAWG answers a bogus
 * filter with 200 OK and `count: 0`. `platforms=pc` — a slug that looks
 * perfectly reasonable, since that endpoint only accepts ids — imports nothing
 * and reports nothing. Without this check, a typo on the console would be
 * indistinguishable from "RAWG has no such game".
 *
 * The valid values travel with it: the message is read by someone who is about
 * to retype the command.
 */
final class UnknownRawgFilterException extends \InvalidArgumentException
{
    /** @param list<string> $available */
    public function __construct(
        public readonly string $kind,
        public readonly string $slug,
        public readonly array $available,
    ) {
        // Worded so that no agreement is needed: "Genre" is masculine and
        // "Plateforme" feminine, and a shared sentence cannot inflect for both.
        parent::__construct(\sprintf(
            "%s « %s » : valeur inconnue de RAWG. Valeurs acceptées :\n%s",
            $kind,
            $slug,
            implode(', ', $available),
        ));
    }
}
