<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * One line of the leaderboard.
 *
 * A DTO rather than the raw array the aggregate query returns: the template
 * reads entry.bestScore, not entry['best_score'], and PHPStan checks the four
 * fields exist. It also carries the rank, which no column holds — see
 * GameSessionRepository::withRanks().
 *
 * userId is here only so the page can highlight the line of the player reading
 * it; it is never printed.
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
