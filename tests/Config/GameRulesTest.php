<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Config\GameRules;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The invariants used to be checked by each calculator; they now live in one
 * place, so a misconfigured parameter fails at container build time rather than
 * at the first round played.
 */
#[CoversClass(GameRules::class)]
final class GameRulesTest extends TestCase
{
    public function testTheDefaultRulesOfTheProjectAreAccepted(): void
    {
        $rules = new GameRules(45, 25, 0.3, 1000, 5);

        self::assertSame(45, $rules->roundDuration);
        self::assertSame(25, $rules->roundTiles);
        self::assertSame(0.3, $rules->gracePeriod);
        self::assertSame(1000, $rules->baseScore);
        self::assertSame(5, $rules->roundsPerSession);
    }

    #[DataProvider('provideInvalidRules')]
    public function testInvalidRulesAreRejectedAtBuildTime(
        int $duration,
        int $tiles,
        float $gracePeriod,
        int $baseScore,
        int $rounds,
    ): void {
        $this->expectException(\InvalidArgumentException::class);

        new GameRules($duration, $tiles, $gracePeriod, $baseScore, $rounds);
    }

    /** @return iterable<string, array{int, int, float, int, int}> */
    public static function provideInvalidRules(): iterable
    {
        yield 'an empty grid has nothing to reveal' => [45, 0, 0.3, 1000, 5];
        yield 'a zero length round expires before it starts' => [0, 25, 0.3, 1000, 5];
        yield 'a negative grace period would punish latency' => [45, 25, -1.0, 1000, 5];
        yield 'a negative base score' => [45, 25, 0.3, -1, 5];
        yield 'a session without a round' => [45, 25, 0.3, 1000, 0];
    }
}
