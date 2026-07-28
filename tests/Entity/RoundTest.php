<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Game;
use App\Entity\GameSession;
use App\Entity\Round;
use App\Enum\RoundStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The transitions of a round, which is where the anti-cheat model actually lives:
 * a score can only be written together with the status and the tile count that
 * justify it.
 */
#[CoversClass(Round::class)]
final class RoundTest extends TestCase
{
    public function testANewRoundIsAttachedToItsSessionAndPending(): void
    {
        $session = $this->session();
        $round = new Round($session, new Game('Hades', 'hades'), 1);

        self::assertSame(RoundStatus::Pending, $round->status);
        self::assertNull($round->startedAt);
        self::assertSame(0, $round->score);
        self::assertTrue($session->rounds->contains($round), 'The round registers itself on its session.');
    }

    /**
     * The column is a TIMESTAMP(0): a start date carrying microseconds would come
     * back truncated on the next request, and the round would silently gain up to
     * a second. Rounding up puts that fraction on the player's side.
     */
    public function testTheStartIsAnchoredOnTheNextWholeSecond(): void
    {
        $round = $this->round();
        $round->start(new \DateTimeImmutable('2026-07-27 10:00:00.400000'));

        self::assertEquals(new \DateTimeImmutable('2026-07-27 10:00:01.000000'), $round->startedAt);
        self::assertSame(RoundStatus::InProgress, $round->status);
    }

    public function testAStartAlreadyOnAWholeSecondIsLeftUntouched(): void
    {
        $round = $this->round();
        $round->start(new \DateTimeImmutable('2026-07-27 10:00:00.000000'));

        self::assertEquals(new \DateTimeImmutable('2026-07-27 10:00:00.000000'), $round->startedAt);
    }

    /** Reloading the page must not hand out a fresh 45 seconds. */
    public function testStartingTwiceKeepsTheFirstClock(): void
    {
        $round = $this->round();
        $round->start(new \DateTimeImmutable('2026-07-27 10:00:00'));
        $round->start(new \DateTimeImmutable('2026-07-27 10:00:30'));

        self::assertEquals(new \DateTimeImmutable('2026-07-27 10:00:00'), $round->startedAt);
    }

    public function testFoundRecordsTheScoreTheStatusAndTheEnd(): void
    {
        $round = $this->round();
        $endedAt = new \DateTimeImmutable('2026-07-27 10:00:12');

        $round->markFound(5, 800, $endedAt);

        self::assertSame(RoundStatus::Found, $round->status);
        self::assertSame(5, $round->revealedTiles);
        self::assertSame(800, $round->score);
        self::assertSame($endedAt, $round->endedAt);
        self::assertTrue($round->status->isOver());
    }

    public function testGivingUpAndRunningOutOfTimeAreBothWorthlessButDistinct(): void
    {
        $skipped = $this->round();
        $skipped->markSkipped(3, new \DateTimeImmutable());

        $expired = $this->round();
        $expired->markExpired(25, new \DateTimeImmutable());

        self::assertSame(RoundStatus::Skipped, $skipped->status);
        self::assertSame(RoundStatus::Failed, $expired->status);
        self::assertSame(0, $skipped->score);
        self::assertSame(0, $expired->score);
    }

    /** The column holds 255 characters; a pasted novel must not break the flush. */
    public function testALongAnswerIsTruncatedToTheColumnWidth(): void
    {
        $round = $this->round();
        $round->recordAttempt(str_repeat('é', 400));

        self::assertSame(255, mb_strlen((string) $round->submittedAnswer));
    }

    /** The seed drives the tile order, which has to differ from one round to the next. */
    public function testTheRevealSeedFallsBackOnTheRoundNumberBeforePersistence(): void
    {
        self::assertSame(3, (new Round($this->session(), new Game('Celeste', 'celeste'), 3))->revealSeed());
    }

    private function round(): Round
    {
        return new Round($this->session(), new Game('Hades', 'hades'), 1);
    }

    private function session(): GameSession
    {
        return GameSession::forGuest(new \DateTimeImmutable('2026-07-27 10:00:00'), 'guest-session');
    }
}
