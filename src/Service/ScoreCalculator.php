<?php

declare(strict_types=1);

namespace App\Service;

use App\Config\GameRules;

/**
 * Turns a number of revealed tiles into the score of a round.
 *
 * Linear decay: the whole grid revealed is worth nothing, and every tile costs
 * the same. Kept free of Doctrine and HTTP so it stays unit testable.
 */
final readonly class ScoreCalculator
{
    public function __construct(
        private GameRules $rules,
    ) {
    }

    /** Score of a round answered after $revealedTiles tiles, never negative. */
    public function scoreFor(int $revealedTiles): int
    {
        if ($revealedTiles < 0) {
            throw new \InvalidArgumentException('A round cannot reveal a negative number of tiles.');
        }

        return max(0, $this->rules->baseScore - $this->penaltyPerTile() * $revealedTiles);
    }

    /** Points lost per revealed tile, displayed in the rules. */
    public function penaltyPerTile(): int
    {
        return intdiv($this->rules->baseScore, $this->rules->roundTiles);
    }

    /**
     * Highest score a full session can reach, the scale every score is shown
     * against.
     *
     * No $rounds argument: every caller passed the very same
     * GameRules::$roundsPerSession, and a parameter nobody varies is an
     * invitation to display a score against a scale the game does not use.
     */
    public function maxSessionScore(): int
    {
        return $this->rules->baseScore * $this->rules->roundsPerSession;
    }
}
