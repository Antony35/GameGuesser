<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Game;
use App\Entity\GameSession;
use App\Entity\Round;
use App\Enum\GameSessionStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GameSession::class)]
final class GameSessionTest extends TestCase
{
    private const string OWNER = 'guest-session-id';

    /** Only one round is reachable at a time: the first one still open. */
    public function testTheCurrentRoundIsTheFirstOpenOne(): void
    {
        $session = $this->sessionWithRounds(3);
        [$first, $second] = $session->rounds->toArray();

        self::assertSame($first, $session->currentRound());

        $first->markFound(5, 800, $this->at('10:00:10'));
        self::assertSame($second, $session->currentRound());
    }

    public function testThereIsNoCurrentRoundOnceEveryRoundIsClosed(): void
    {
        $session = $this->sessionWithRounds(2);

        foreach ($session->rounds as $round) {
            $round->markSkipped(0, $this->at('10:00:10'));
        }

        self::assertNull($session->currentRound());
    }

    public function testARoundIsFoundByItsNumber(): void
    {
        $session = $this->sessionWithRounds(3);

        self::assertSame(2, $session->round(2)?->number);
        self::assertNull($session->round(99), 'The number comes from the URL, so an unknown one must not blow up.');
    }

    public function testTheRunningScoreSumsTheRounds(): void
    {
        $session = $this->sessionWithRounds(3);
        [$first, $second] = $session->rounds->toArray();

        self::assertSame(0, $session->currentScore());

        $first->markFound(5, 800, $this->at('10:00:10'));
        $second->markSkipped(10, $this->at('10:00:30'));

        self::assertSame(800, $session->currentScore());
        self::assertSame(1, $session->foundCount());
    }

    public function testFinishingFreezesTheTotal(): void
    {
        $session = $this->sessionWithRounds(2);
        [$first, $second] = $session->rounds->toArray();
        $first->markFound(5, 800, $this->at('10:00:10'));
        $second->markFound(0, 1000, $this->at('10:01:00'));

        $session->finish($this->at('10:01:05'));

        self::assertSame(GameSessionStatus::Finished, $session->status);
        self::assertSame(1800, $session->totalScore);
        self::assertEquals($this->at('10:01:05'), $session->endedAt);
        self::assertTrue($session->status->isOver());
    }

    /**
     * closeExpiredRounds() and closeRound() can both reach the last round of a
     * session; the second one to arrive must not move the frozen total.
     */
    public function testFinishingTwiceChangesNothing(): void
    {
        $session = $this->sessionWithRounds(1);
        $session->rounds->first()->markFound(5, 800, $this->at('10:00:10'));

        $session->finish($this->at('10:00:11'));
        $session->finish($this->at('10:05:00'));

        self::assertSame(800, $session->totalScore);
        self::assertEquals($this->at('10:00:11'), $session->endedAt);
    }

    public function testAddingTheSameRoundTwiceDoesNotDuplicateIt(): void
    {
        $session = $this->sessionWithRounds(1);
        $round = $session->rounds->first();

        $session->addRound($round);

        self::assertCount(1, $session->rounds);
    }

    private function sessionWithRounds(int $count): GameSession
    {
        $session = GameSession::forGuest($this->at('10:00:00'), self::OWNER);

        for ($number = 1; $number <= $count; ++$number) {
            new Round($session, new Game('Game '.$number, 'game-'.$number), $number);
        }

        return $session;
    }

    private function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-07-27 '.$time);
    }
}
