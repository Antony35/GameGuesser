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
        public GameRules $rules,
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

    /** Highest score a full session can reach, used by the leaderboard scale. */
    public function maxSessionScore(int $rounds): int
    {
        return $this->rules->baseScore * $rounds;
    }
}
