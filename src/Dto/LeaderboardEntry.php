<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * One line of the leaderboard.
 *
 * $rank is held by no column: see GameSessionRepository::withRanks(). $userId is
 * only there so the page can highlight the line of the player reading it, and is
 * never printed.
 */
final readonly class LeaderboardEntry
{
    public function __construct(
        public int $rank,
        public int $userId,
        public string $nickname,
        public int $bestScore,
        public int $playedSessions,
    ) {
    }
}
