<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Config\GameRules;
use App\Entity\Game;
use App\Entity\GameSession;
use App\Entity\Round;
use App\Enum\GameSessionStatus;
use App\Enum\RoundStatus;
use App\Exception\NotEnoughGamesException;
use App\Exception\RoundAlreadyClosedException;
use App\Repository\GameRepository;
use App\Service\AnswerValidator;
use App\Service\GameSessionManager;
use App\Service\RevealCalculator;
use App\Service\ScoreCalculator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The manager is where the server asserts its authority: every number it writes
 * is recomputed from the clock, never taken from the request.
 *
 * Doctrine is mocked — nothing here needs a database — but the three calculators
 * are the real ones: mocking them would only test that the manager calls methods,
 * not that a round is scored correctly.
 *
 * With the default rules, a tile falls every 1.8 s after a 0.3 s grace period, so
 * 12 s of play means 6 tiles and 1000 - 6 x 40 = 760 points.
 */
#[CoversClass(GameSessionManager::class)]
final class GameSessionManagerTest extends TestCase
{
    private const string START = '2026-07-27 10:00:00';
    private const string OWNER = 'guest-session-id';

    private MockClock $clock;

    /** A stub and not a mock: the test asserts what the manager built, not who it called. */
    private GameRepository&Stub $gameRepository;

    protected function setUp(): void
    {
        $this->clock = new MockClock(new \DateTimeImmutable(self::START));
        $this->gameRepository = $this->createStub(GameRepository::class);
    }

    public function testStartingASessionCreatesEveryRoundAtOnce(): void
    {
        $games = $this->games(5);
        $this->gameRepository->method('pickRandom')->willReturn($games);

        $session = $this->manager()->start(null, self::OWNER);

        self::assertCount(5, $session->rounds);
        self::assertSame(self::OWNER, $session->sessionId);
        self::assertSame(GameSessionStatus::InProgress, $session->status);
        self::assertEquals($this->clock->now(), $session->startedAt);
        self::assertSame([1, 2, 3, 4, 5], array_map(
            static fn (Round $round): int => $round->number,
            $session->rounds->toArray(),
        ));
        self::assertSame($games, array_map(
            static fn (Round $round): Game => $round->game,
            $session->rounds->toArray(),
        ), 'The drawn order is the order played.');
    }

    /** An empty catalogue must say so, not hand out a session with three rounds. */
    public function testAnIncompleteCatalogueIsRefused(): void
    {
        $this->gameRepository->method('pickRandom')->willReturn($this->games(3));

        try {
            $this->manager()->start(null, self::OWNER);
            self::fail('A session cannot start without enough games.');
        } catch (NotEnoughGamesException $exception) {
            self::assertSame(3, $exception->available);
            self::assertSame(5, $exception->required);
        }
    }

    public function testTheClockOfARoundStartsOnceAndOnlyOnce(): void
    {
        $manager = $this->manager();
        $round = $this->round();

        $manager->startRound($round);
        $startedAt = $round->startedAt;

        $this->clock->sleep(20);
        $manager->startRound($round);

        self::assertEquals($startedAt, $round->startedAt);
    }

    public function testACorrectAnswerIsScoredOnTheElapsedTime(): void
    {
        $round = $this->startedRound();
        $this->clock->sleep(12);

        $outcome = $this->manager()->submitAnswer($round, 'hades');

        self::assertTrue($outcome->correct);
        self::assertSame(RoundStatus::Found, $outcome->status);
        self::assertSame(6, $outcome->revealedTiles);
        self::assertSame(760, $outcome->score);
        self::assertSame('Hades', $outcome->title, 'A closed round may release the title.');
        self::assertSame(760, $round->score);
    }

    /** Unlimited attempts: only time costs points. */
    public function testAWrongAnswerLeavesTheRoundOpenAndCostsNothing(): void
    {
        $round = $this->startedRound();
        $this->clock->sleep(12);

        $outcome = $this->manager()->submitAnswer($round, 'celeste');

        self::assertFalse($outcome->correct);
        self::assertFalse($outcome->status->isOver());
        self::assertSame(0, $outcome->score);
        self::assertNull($outcome->title, 'An open round must never leak the title.');
        self::assertSame(RoundStatus::InProgress, $round->status);
        self::assertSame('celeste', $round->submittedAnswer);
    }

    /** The answer may be right; if it arrives after the deadline it is worth nothing. */
    public function testAnAnswerArrivingTooLateFailsTheRound(): void
    {
        $round = $this->startedRound();
        $this->clock->sleep(60);

        $outcome = $this->manager()->submitAnswer($round, 'hades');

        self::assertFalse($outcome->correct);
        self::assertSame(RoundStatus::Failed, $outcome->status);
        self::assertSame(0, $outcome->score);
        self::assertSame(25, $outcome->revealedTiles);
    }

    /**
     * The client posts to the same endpoint whether the player gave up or the
     * timer ran out: the server compares the elapsed time and decides.
     */
    public function testTheServerTellsGivingUpFromRunningOutOfTime(): void
    {
        $early = $this->startedRound();
        $this->clock->sleep(10);
        self::assertSame(RoundStatus::Skipped, $this->manager()->skip($early)->status);

        $this->clock->modify(self::START);
        $late = $this->startedRound();
        $this->clock->sleep(60);
        self::assertSame(RoundStatus::Failed, $this->manager()->skip($late)->status);
    }

    public function testAClosedRoundCannotBeAnsweredAgain(): void
    {
        $round = $this->startedRound();
        $this->clock->sleep(12);
        $this->manager()->submitAnswer($round, 'hades');

        $this->expectException(RoundAlreadyClosedException::class);

        $this->manager()->submitAnswer($round, 'hades');
    }

    public function testClosingTheLastRoundEndsTheSession(): void
    {
        $round = $this->startedRound(rounds: 1);
        $this->clock->sleep(12);

        $outcome = $this->manager()->submitAnswer($round, 'hades');

        self::assertTrue($outcome->sessionOver);
        self::assertSame(GameSessionStatus::Finished, $round->gameSession->status);
        self::assertSame(760, $round->gameSession->totalScore);
    }

    /**
     * The player closed their tab mid-round. The browser timer stopped, the
     * server clock did not: the round is settled on the next display.
     */
    public function testARoundLeftOpenIsClosedWhenTheSessionComesBack(): void
    {
        $round = $this->startedRound(rounds: 1);
        $this->clock->sleep(300);

        $this->manager()->closeExpiredRounds($round->gameSession);

        self::assertSame(RoundStatus::Failed, $round->status);
        self::assertSame(25, $round->revealedTiles);
        self::assertSame(GameSessionStatus::Finished, $round->gameSession->status);
    }

    public function testARoundStillWithinItsTimeIsLeftAlone(): void
    {
        $round = $this->startedRound();
        $this->clock->sleep(30);

        $this->manager()->closeExpiredRounds($round->gameSession);

        self::assertSame(RoundStatus::InProgress, $round->status);
    }

    /** The grid the page draws is the count the server would score right now. */
    public function testTheDisplayedStateMatchesTheServerClock(): void
    {
        $manager = $this->manager();
        $round = $this->startedRound();
        $this->clock->sleep(12);

        self::assertSame(6, $manager->revealedTiles($round));
        self::assertSame(33.0, $manager->remainingSeconds($round));
    }

    /** A closed round freezes its grid: reopening the page must not reveal more. */
    public function testAClosedRoundKeepsTheTileCountItWasScoredOn(): void
    {
        $manager = $this->manager();
        $round = $this->startedRound();
        $this->clock->sleep(12);
        $manager->submitAnswer($round, 'hades');

        $this->clock->sleep(300);

        self::assertSame(6, $manager->revealedTiles($round));
    }

    private function manager(): GameSessionManager
    {
        $rules = new GameRules(45, 25, 0.3, 1000, 5);

        return new GameSessionManager(
            $this->createStub(EntityManagerInterface::class),
            $this->gameRepository,
            new RevealCalculator($rules),
            new ScoreCalculator($rules),
            new AnswerValidator(),
            $rules,
            $this->clock,
        );
    }

    /** First round of a session, its clock already running at self::START. */
    private function startedRound(int $rounds = 5): Round
    {
        $round = $this->round($rounds);
        $this->manager()->startRound($round);

        return $round;
    }

    private function round(int $rounds = 5): Round
    {
        $session = GameSession::forGuest($this->clock->now(), self::OWNER);

        foreach ($this->games($rounds) as $index => $game) {
            new Round($session, $game, $index + 1);
        }

        $first = $session->rounds->first();
        self::assertInstanceOf(Round::class, $first);

        return $first;
    }

    /**
     * The first game is always Hades, the one the answer tests type.
     *
     * @return list<Game>
     */
    private function games(int $count): array
    {
        $titles = ['Hades', 'Celeste', 'Stardew Valley', 'Hollow Knight', 'Disco Elysium'];

        return array_map(
            static fn (int $index): Game => new Game($titles[$index], strtolower(str_replace(' ', '-', $titles[$index]))),
            range(0, $count - 1),
        );
    }
}
