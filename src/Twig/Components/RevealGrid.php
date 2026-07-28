<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Config\GameRules;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The grid of tiles laid over a cover.
 *
 * No prop at all: how many tiles the grid holds is a rule of the game, so it is
 * read from GameRules rather than handed over by whoever renders it. A caller
 * cannot draw a 4x4 grid by mistake.
 */
#[AsTwigComponent]
final class RevealGrid
{
    public function __construct(
        private readonly GameRules $rules,
    ) {
    }

    public function tiles(): int
    {
        return $this->rules->roundTiles;
    }
}
