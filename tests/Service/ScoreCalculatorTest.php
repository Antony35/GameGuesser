<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Config\GameRules;
use App\Service\ScoreCalculator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ScoreCalculator::class)]
final class ScoreCalculatorTest extends TestCase
{
    private const int BASE_SCORE = 1000;
    private const int ROUND_TILES = 25;

    /** Not used by this calculator, but GameRules validates the whole set. */
    private const int ROUND_DURATION = 45;
    private const float GRACE_PERIOD = 0.3;
    private const int ROUNDS_PER_SESSION = 5;

    #[DataProvider('provideScores')]
    public function testScoreDecreasesByOnePenaltyPerTile(int $revealedTiles, int $expected): void
    {
        self::assertSame($expected, $this->calculator()->scoreFor($revealedTiles));
    }

    /** @return iterable<string, array{int, int}> */
    public static function provideScores(): iterable
    {
        yield 'instant answer keeps the full score' => [0, 1000];
        yield 'one tile costs one penalty' => [1, 960];
        yield 'a fifth of the grid' => [5, 800];
        yield 'half way' => [13, 480];
        yield 'almost the whole grid' => [24, 40];
        yield 'grid fully revealed is worth nothing' => [25, 0];
        yield 'never negative' => [30, 0];
    }

    public function testPenaltyIsDerivedFromTheBaseScoreAndTheGridSize(): void
    {
        self::assertSame(40, $this->calculator()->penaltyPerTile());
        self::assertSame(50, $this->calculator(baseScore: 1000, roundTiles: 20)->penaltyPerTile());
    }

    public function testMaxSessionScore(): void
    {
        self::assertSame(5000, $this->calculator()->maxSessionScore(5));
    }

    public function testNegativeTileCountIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->calculator()->scoreFor(-1);
    }

    private function calculator(int $baseScore = self::BASE_SCORE, int $roundTiles = self::ROUND_TILES): ScoreCalculator
    {
        return new ScoreCalculator(new GameRules(
            self::ROUND_DURATION,
            $roundTiles,
            self::GRACE_PERIOD,
            $baseScore,
            self::ROUNDS_PER_SESSION,
        ));
    }
}
