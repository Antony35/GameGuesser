<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Service\ScoreCalculator;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * A session score, shown against what a session can reach.
 *
 * The reason a component beats an {% include %} here: being a class, it injects
 * ScoreCalculator and works the ceiling out itself. Three controllers used to
 * pass a max_score down — three chances to disagree on what a perfect game is
 * worth.
 */
#[AsTwigComponent]
final class ScoreBadge
{
    /** Points scored over a whole session. */
    public int $score = 0;

    /** Tone thresholds. Not in GameRules: these decide a colour, not a score. */
    private const float HIGH_RATIO = 0.66;
    private const float MID_RATIO = 0.33;

    public function __construct(
        private readonly ScoreCalculator $scoreCalculator,
    ) {
    }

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
