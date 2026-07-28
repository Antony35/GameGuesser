<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Service\ScoreCalculator;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * A session score, shown against what a session can reach.
 *
 * This is the whole reason a Twig Component beats an {% include %} here: the
 * component is a class, so it takes ScoreCalculator in its constructor and works
 * the ceiling out on its own. Before it, PlayController::result() and
 * ProfileController both computed max_score and passed it down, and the
 * leaderboard would have made a third — three chances to disagree on what a
 * perfect game is worth.
 *
 * The class is not readonly: $score is a prop, filled by the component system
 * from the <twig:ScoreBadge :score="…"> call, hence public and mutable. The
 * injected services stay readonly.
 */
#[AsTwigComponent]
final class ScoreBadge
{
    /** Points scored over a whole session. */
    public int $score = 0;

    /**
     * Thresholds of the three tones, as a share of the maximum.
     *
     * Not in GameRules and not in services.yaml: this decides a colour, not a
     * score. A rule of the game changes what a player earns, these two numbers
     * only change what the badge looks like.
     */
    private const float HIGH_RATIO = 0.66;
    private const float MID_RATIO = 0.33;

    public function __construct(
        private readonly ScoreCalculator $scoreCalculator,
    ) {
    }

    /** Highest score a full session can reach. */
    public function max(): int
    {
        return $this->scoreCalculator->maxSessionScore();
    }

    /** Share of the maximum, between 0 and 1, for the CSS gauge. */
    public function ratio(): float
    {
        $max = $this->max();

        return $max > 0 ? min(1.0, $this->score / $max) : 0.0;
    }

    public function tone(): string
    {
        return match (true) {
            $this->ratio() >= self::HIGH_RATIO => 'high',
            $this->ratio() >= self::MID_RATIO => 'mid',
            default => 'low',
        };
    }
}
