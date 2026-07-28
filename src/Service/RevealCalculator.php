<?php

declare(strict_types=1);

namespace App\Service;

use App\Config\GameRules;

/**
 * Turns the time elapsed since a round started into a number of revealed tiles.
 *
 * The anti-cheat piece: the browser timer is a display, this recomputes the count
 * from Round::$startedAt before any answer is scored.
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
     * The grace period is subtracted from the elapsed time, so an answer sent
     * just before a tile appears is scored on the previous count: latency plays
     * in the player's favour, never against them.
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
     * Seeded rather than drawn at random, so reloading a round shows the very
     * same partial image — hammering F5 until the interesting part of the cover
     * shows up is not a strategy. The hash keeps it deterministic without
     * touching the global mt_rand() state.
     *
     * @return list<int>
     */
    public function revealOrder(int $seed): array
    {
        $tiles = range(0, $this->rules->roundTiles - 1);

        usort($tiles, static fn (int $a, int $b): int => crc32($seed.':'.$a) <=> crc32($seed.':'.$b) ?: $a <=> $b);

        return $tiles;
    }

    public function isExpired(float $elapsedSeconds): bool
    {
        return $elapsedSeconds - $this->rules->gracePeriod >= $this->rules->roundDuration;
    }

    public function revealedTilesSince(\DateTimeImmutable $startedAt, \DateTimeImmutable $now): int
    {
        return $this->revealedTiles($this->elapsedSeconds($startedAt, $now));
    }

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
     * Built in integer microseconds: subtracting two Unix timestamps read as
     * floats loses the sub-second part the grace period is made of, a double
     * having no digits left for it at that magnitude.
     */
    public function elapsedSeconds(\DateTimeImmutable $startedAt, \DateTimeImmutable $now): float
    {
        $seconds = $now->getTimestamp() - $startedAt->getTimestamp();
        $microseconds = (int) $now->format('u') - (int) $startedAt->format('u');

        return ($seconds * 1_000_000 + $microseconds) / 1_000_000;
    }
}
