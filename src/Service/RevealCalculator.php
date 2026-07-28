<?php

declare(strict_types=1);

namespace App\Service;

use App\Config\GameRules;

/**
 * Converts the time elapsed since a round started into a number of revealed tiles.
 *
 * This is the anti-cheat piece: the browser timer is only a display, the server
 * recomputes the count from Round::$startedAt before scoring an answer.
 */
final readonly class RevealCalculator
{
    public function __construct(
        private GameRules $rules,
    ) {
    }

    /** Seconds between two tile reveals. */
    public function interval(): float
    {
        return $this->rules->roundDuration / $this->rules->roundTiles;
    }

    /**
     * Number of tiles revealed after $elapsedSeconds, capped by the grid size.
     *
     * The grace period is subtracted from the elapsed time, so an answer sent
     * just before a tile appears is scored on the previous count: network latency
     * always plays in the player's favour, never against them.
     */
    public function revealedTiles(float $elapsedSeconds): int
    {
        $effective = $elapsedSeconds - $this->rules->gracePeriod;

        if ($effective <= 0) {
            return 0;
        }

        return min($this->rules->roundTiles, (int) floor($effective / $this->interval()));
    }

    /**
     * Order in which the tiles fall, as a permutation of their indexes.
     *
     * Derived from a seed instead of being drawn at random, so reloading a round
     * shows the very same partial image: a player cannot hammer F5 to redraw the
     * order until the interesting part of the cover shows up. The hash keeps it
     * deterministic without touching the global mt_rand() state.
     *
     * @return list<int>
     */
    public function revealOrder(int $seed): array
    {
        $tiles = range(0, $this->rules->roundTiles - 1);

        usort($tiles, static fn (int $a, int $b): int => crc32($seed.':'.$a) <=> crc32($seed.':'.$b) ?: $a <=> $b);

        return $tiles;
    }

    /** True once the round can no longer be answered. */
    public function isExpired(float $elapsedSeconds): bool
    {
        return $elapsedSeconds - $this->rules->gracePeriod >= $this->rules->roundDuration;
    }

    /** Tiles revealed between the round start and $now. */
    public function revealedTilesSince(\DateTimeImmutable $startedAt, \DateTimeImmutable $now): int
    {
        return $this->revealedTiles($this->elapsedSeconds($startedAt, $now));
    }

    /** True once the round started at $startedAt can no longer be answered. */
    public function isExpiredSince(\DateTimeImmutable $startedAt, \DateTimeImmutable $now): bool
    {
        return $this->isExpired($this->elapsedSeconds($startedAt, $now));
    }

    /** Seconds left to answer, floored at zero, used to seed the display timer. */
    public function remainingSecondsSince(\DateTimeImmutable $startedAt, \DateTimeImmutable $now): float
    {
        return max(0.0, $this->rules->roundDuration - $this->elapsedSeconds($startedAt, $now));
    }

    /**
     * $now is always given by the caller: this service must not read the clock.
     * Its only job is to turn two instants into a number, and a hidden call to
     * new \DateTimeImmutable() would put an untestable input in the middle of it.
     *
     * The difference is built in integer microseconds. Subtracting two Unix
     * timestamps read as floats loses the sub-second part the grace period is
     * made of: at that magnitude a double has no digits left for it.
     */
    public function elapsedSeconds(\DateTimeImmutable $startedAt, \DateTimeImmutable $now): float
    {
        $seconds = $now->getTimestamp() - $startedAt->getTimestamp();
        $microseconds = (int) $now->format('u') - (int) $startedAt->format('u');

        return ($seconds * 1_000_000 + $microseconds) / 1_000_000;
    }
}
