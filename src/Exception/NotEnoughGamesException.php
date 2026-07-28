<?php

declare(strict_types=1);

namespace App\Exception;

/** Raised when the catalogue holds fewer playable games than a session needs. */
final class NotEnoughGamesException extends \RuntimeException
{
    public function __construct(
        public readonly int $available,
        public readonly int $required,
    ) {
        parent::__construct(\sprintf('Only %d playable game(s) in the catalogue, %d needed.', $available, $required));
    }
}
