<?php

declare(strict_types=1);

namespace App\Service;

use App\Config\GameRules;
use App\Dto\RoundOutcome;
use App\Entity\GameSession;
use App\Entity\Round;
use App\Entity\User;
use App\Exception\NotEnoughGamesException;
use App\Exception\RoundAlreadyClosedException;
use App\Repository\GameRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Orchestrates a game session: creation, round transitions, final score.
 *
 * The only class here that talks to Doctrine, and it owns no rule of its own —
 * every number it writes comes from one of the three calculators, and nothing it
 * reads comes from the browser.
 *
 * The clock is injected, and the user is a parameter rather than something read
 * from Security: both are what let this class be unit tested with no HTTP context
 * and a MockClock, where "twelve seconds have passed" is a literal.
 */
final readonly class GameSessionManager
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GameRepository $gameRepository,
        private RevealCalculator $revealCalculator,
        private ScoreCalculator $scoreCalculator,
        private AnswerValidator $answerValidator,
        private GameRules $rules,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Draws the games and creates the session with all of its rounds at once.
     *
     * A logged in player wins over the HTTP session: their session carries no
     * sessionId, so it keeps working once the cookie is gone.
     *
     * @param string $guestSessionId used only when $user is null
     *
     * @throws NotEnoughGamesException when the catalogue cannot fill a session
     */
    public function start(?User $user, string $guestSessionId): GameSession
    {
        $games = $this->gameRepository->pickRandom($this->rules->roundsPerSession);

        if (\count($games) < $this->rules->roundsPerSession) {
            throw new NotEnoughGamesException(\count($games), $this->rules->roundsPerSession);
        }

        $session = null === $user
            ? GameSession::forGuest($this->clock->now(), $guestSessionId)
            : GameSession::forUser($this->clock->now(), $user);

        foreach ($games as $index => $game) {
            // Constructing a Round attaches it to the session; cascade: persist
            // saves the whole graph from the single persist() below.
            new Round($session, $game, $index + 1);
        }

        $this->entityManager->persist($session);
        $this->entityManager->flush();

        return $session;
    }

    /** Idempotent. */
    public function startRound(Round $round): void
    {
        if (null !== $round->startedAt) {
            return;
        }

        $round->start($this->clock->now());
        $this->entityManager->flush();
    }

    /**
     * Scores an answer against the server clock.
     *
     * A wrong answer costs nothing but the time it took to type: the score only
     * depends on the tiles revealed. An answer arriving after the deadline closes
     * the round as Failed, whatever it said.
     *
     * @throws RoundAlreadyClosedException
     */
    public function submitAnswer(Round $round, string $answer): RoundOutcome
    {
        $now = $this->clock->now();
        $startedAt = $this->openRoundStart($round, $now);
        $revealedTiles = $this->revealCalculator->revealedTilesSince($startedAt, $now);

        if ($this->revealCalculator->isExpiredSince($startedAt, $now)) {
            $round->markExpired($revealedTiles, $now);

            return $this->closeRound($round, $now);
        }

        if (!$this->answerValidator->isCorrect($answer, $round->game->title)) {
            $this->entityManager->flush();

            return RoundOutcome::wrongAnswer();
        }

        $round->markFound($revealedTiles, $this->scoreCalculator->scoreFor($revealedTiles), $now);

        return $this->closeRound($round, $now);
    }

    /**
     * "I don't know", and the timeout the browser reports.
     *
     * The client never says which one: the elapsed time decides, so a player
     * cannot claim to have given up early to hide a timeout.
     *
     * @throws RoundAlreadyClosedException
     */
    public function skip(Round $round): RoundOutcome
    {
        $now = $this->clock->now();
        $startedAt = $this->openRoundStart($round, $now);
        $revealedTiles = $this->revealCalculator->revealedTilesSince($startedAt, $now);

        if ($this->revealCalculator->isExpiredSince($startedAt, $now)) {
            $round->markExpired($revealedTiles, $now);
        } else {
            $round->markSkipped($revealedTiles, $now);
        }

        return $this->closeRound($round, $now);
    }

    /**
     * Settles a session displayed again after the player closed their tab: the
     * timer stopped with the browser, the server clock did not.
     */
    public function closeExpiredRounds(GameSession $session): void
    {
        $now = $this->clock->now();
        $changed = false;

        foreach ($session->rounds as $round) {
            if ($round->status->isOver() || null === $round->startedAt) {
                continue;
            }

            if ($this->revealCalculator->isExpiredSince($round->startedAt, $now)) {
                $round->markExpired($this->revealCalculator->revealedTilesSince($round->startedAt, $now), $now);
                $changed = true;
            }
        }

        if ($changed) {
            $this->finishIfComplete($session, $now);
            $this->entityManager->flush();
        }
    }

    /** Tiles a round shows right now, used to render the grid. */
    public function revealedTiles(Round $round): int
    {
        if (null === $round->startedAt) {
            return 0;
        }

        return $round->status->isOver()
            ? ($round->revealedTiles ?? 0)
            : $this->revealCalculator->revealedTilesSince($round->startedAt, $this->clock->now());
    }

    public function remainingSeconds(Round $round): float
    {
        if (null === $round->startedAt) {
            return (float) $this->rules->roundDuration;
        }

        return $this->revealCalculator->remainingSecondsSince($round->startedAt, $this->clock->now());
    }

    /**
     * Guards every submission and returns a non-null start date.
     *
     * A displayed round is always started, but a replayed POST could arrive
     * before its GET, so the clock is started here too.
     */
    private function openRoundStart(Round $round, \DateTimeImmutable $now): \DateTimeImmutable
    {
        if ($round->status->isOver()) {
            throw new RoundAlreadyClosedException();
        }

        $round->start($now);

        return $round->startedAt ?? $now;
    }

    private function closeRound(Round $round, \DateTimeImmutable $now): RoundOutcome
    {
        $session = $round->gameSession;
        $this->finishIfComplete($session, $now);
        $this->entityManager->flush();

        return RoundOutcome::closed($round, $session->status->isOver());
    }

    private function finishIfComplete(GameSession $session, \DateTimeImmutable $now): void
    {
        if (null === $session->currentRound) {
            $session->finish($now);
        }
    }
}
