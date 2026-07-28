<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Aggregates over the finished sessions, for the admin dashboard.
 *
 * Sessions still in progress are left out on purpose: their totalScore is 0
 * until finish() freezes it, so counting them would drag the average down with
 * scores that do not exist yet.
 */
final readonly class SessionStatistics
{
    public function __construct(
        /** Finished sessions, guests included: they were played too. */
        public int $finishedSessions,
        /** Registered players who finished at least one, guests excluded by nature. */
        public int $players,
        public float $averageScore,
        public int $bestScore,
    ) {
    }
}
