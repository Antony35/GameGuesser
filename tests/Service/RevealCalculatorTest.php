<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Config\GameRules;
use App\Service\RevealCalculator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RevealCalculator::class)]
final class RevealCalculatorTest extends TestCase
{
    private const int ROUND_DURATION = 45;
    private const int ROUND_TILES = 25;
    private const float GRACE_PERIOD = 0.3;

    /** Not used by this calculator, but GameRules validates the whole set. */
    private const int BASE_SCORE = 1000;
    private const int ROUNDS_PER_SESSION = 5;

    public function testIntervalIsDerivedFromTheDurationAndTheGridSize(): void
    {
        self::assertSame(1.8, $this->calculator()->interval());
    }

    #[DataProvider('provideElapsedTimes')]
    public function testRevealedTiles(float $elapsedSeconds, int $expected): void
    {
        self::assertSame($expected, $this->calculator()->revealedTiles($elapsedSeconds));
    }

    /** @return iterable<string, array{float, int}> */
    public static function provideElapsedTimes(): iterable
    {
        yield 'round just started' => [0.0, 0];
        yield 'inside the grace period' => [0.3, 0];
        yield 'just before the first tile' => [2.09, 0];
        yield 'first tile, one interval after the grace period' => [2.1, 1];
        yield 'just before the second tile' => [3.89, 1];
        yield 'second tile' => [3.9, 2];
        yield 'five tiles' => [9.3, 5];
        yield 'nominal duration, last tile still hidden' => [45.0, 24];
        yield 'last tile' => [45.3, 25];
        yield 'capped by the grid size' => [120.0, 25];
        yield 'a clock skew cannot produce negative tiles' => [-5.0, 0];
    }

    #[DataProvider('provideExpirations')]
    public function testIsExpired(float $elapsedSeconds, bool $expected): void
    {
        self::assertSame($expected, $this->calculator()->isExpired($elapsedSeconds));
    }

    /** @return iterable<string, array{float, bool}> */
    public static function provideExpirations(): iterable
    {
        yield 'round just started' => [0.0, false];
        yield 'nominal duration, still answerable thanks to the grace period' => [45.0, false];
        yield 'last moment' => [45.29, false];
        yield 'deadline reached' => [45.3, true];
        yield 'long gone' => [600.0, true];
    }

    public function testTilesAreCountedFromTheRoundStart(): void
    {
        $startedAt = new \DateTimeImmutable('2026-07-27 10:00:00.000000');
        $now = new \DateTimeImmutable('2026-07-27 10:00:09.300000');

        self::assertSame(5, $this->calculator()->revealedTilesSince($startedAt, $now));
        self::assertFalse($this->calculator()->isExpiredSince($startedAt, $now));
    }

    public function testAnAbandonedRoundIsExpired(): void
    {
        $startedAt = new \DateTimeImmutable('2026-07-27 10:00:00');
        $now = new \DateTimeImmutable('2026-07-27 10:05:00');

        self::assertSame(self::ROUND_TILES, $this->calculator()->revealedTilesSince($startedAt, $now));
        self::assertTrue($this->calculator()->isExpiredSince($startedAt, $now));
    }

    /**
     * Sub-second precision is what the grace period is made of: reading the
     * timestamps as integers would silently drop it.
     */
    public function testSubSecondPrecisionIsKept(): void
    {
        $startedAt = new \DateTimeImmutable('2026-07-27 10:00:00.000000');

        self::assertSame(0, $this->calculator()->revealedTilesSince($startedAt, new \DateTimeImmutable('2026-07-27 10:00:02.099000')));
        self::assertSame(1, $this->calculator()->revealedTilesSince($startedAt, new \DateTimeImmutable('2026-07-27 10:00:02.100000')));
    }

    public function testRemainingSecondsAreFlooredAtZero(): void
    {
        $startedAt = new \DateTimeImmutable('2026-07-27 10:00:00.000000');

        self::assertSame(35.0, $this->calculator()->remainingSecondsSince($startedAt, new \DateTimeImmutable('2026-07-27 10:00:10')));
        self::assertSame(0.0, $this->calculator()->remainingSecondsSince($startedAt, new \DateTimeImmutable('2026-07-27 10:02:00')));
    }

    public function testRevealOrderIsAPermutationOfEveryTile(): void
    {
        $order = $this->calculator()->revealOrder(42);
        $sorted = $order;
        sort($sorted);

        self::assertCount(self::ROUND_TILES, $order);
        self::assertSame(range(0, self::ROUND_TILES - 1), $sorted);
        self::assertNotSame(range(0, self::ROUND_TILES - 1), $order, 'The tiles should not fall in reading order.');
    }

    /** Same round, same picture: a reload must not redraw the order. */
    public function testRevealOrderIsStableForAGivenSeed(): void
    {
        self::assertSame($this->calculator()->revealOrder(7), $this->calculator()->revealOrder(7));
    }

    /** Otherwise every round would uncover the cover the same way. */
    public function testRevealOrderChangesWithTheSeed(): void
    {
        self::assertNotSame($this->calculator()->revealOrder(7), $this->calculator()->revealOrder(8));
    }

    private function calculator(): RevealCalculator
    {
        return new RevealCalculator(new GameRules(
            self::ROUND_DURATION,
            self::ROUND_TILES,
            self::GRACE_PERIOD,
            self::BASE_SCORE,
            self::ROUNDS_PER_SESSION,
        ));
    }
}
