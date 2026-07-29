<?php

declare(strict_types=1);

namespace App\Service;

use App\Config\GameRules;

/**
 * Turns a number of revealed tiles into the score of a round.
 *
 * Linear decay: the whole grid revealed is worth nothing, every tile costs the
 * same. No Doctrine, no HTTP, so it stays unit testable.
 */
final readonly class ScoreCalculator
{
    public function __construct(
        private GameRules $rules,
    ) {
    }

    public function scoreFor(int $revealedTiles): int
    {
        if ($revealedTiles < 0) {
            throw new \InvalidArgumentException('A round cannot reveal a negative number of tiles.');
        }

        return max(0, $this->rules->baseScore - $this->penaltyPerTile() * $revealedTiles);
    }

    public function penaltyPerTile(): int
    {
        return intdiv($this->rules->baseScore, $this->rules->roundTiles);
    }

    /**
     * The scale every score is shown against.
     *
     * No $rounds argument: every caller passed the same roundsPerSession, and a
     * parameter nobody varies invites a score shown against a scale the game does
     * not use.
     */
    public function maxSessionScore(): int
    {
        return $this->rules->baseScore * $this->rules->roundsPerSession;
    }
}
