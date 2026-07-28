<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Game;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * One game of the admin catalogue.
 *
 * The component batch 5 refused to write for want of a caller. It has one now:
 * the admin list, the first and only screen of the project that displays games
 * as themselves — everywhere else a title is either hidden or already won.
 *
 * What makes it a class rather than an {% include %} is $deletable. Whether a
 * game can be deleted is a rule, not markup, and the same rule is enforced by
 * AdminGameController::delete(). Written in the template it would be a
 * condition on a count that nothing ties to the server-side check; here it has
 * a name, and the card cannot show a button the action would refuse.
 *
 * No injected service, unlike ScoreBadge: the count is handed over by the list,
 * which already fetched it for the whole page. A component querying on its own
 * would put one query behind every card.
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
