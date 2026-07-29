<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Game;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * One game of the admin catalogue, the only screen that shows games as
 * themselves.
 *
 * A class rather than an {% include %} because of $deletable: whether a game can
 * be deleted is a rule, and AdminGameController::delete() enforces the same one.
 * Named here, the card cannot offer a button the action would refuse.
 *
 * Nothing injected, unlike ScoreBadge: the count comes from the list, which
 * fetched it for the whole page. A component querying on its own would put one
 * query behind every card.
 */
#[AsTwigComponent]
final class GameCard
{
    public Game $game;

    /** Rounds already played on this game, from GameRepository::roundCountsFor(). */
    public int $playCount = 0;

    /**
     * A game nobody has played yet can be deleted outright; any other one holds
     * history and is retired by taking its cover away instead.
     */
    public bool $deletable {
        get => 0 === $this->playCount;
    }
}
