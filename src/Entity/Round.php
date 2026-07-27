<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\RoundStatus;
use Doctrine\ORM\Mapping as ORM;

/**
 * One game to guess inside a session.
 *
 * startedAt is the anchor of the whole anti-cheat model: the number of revealed
 * tiles and the score are recomputed from it on every submission, never read
 * from the browser.
 *
 * The transitions are methods rather than setters because they each write three
 * fields at once. Leaving them public would let a caller record a score without
 * closing the round.
 *
 * No repositoryClass: a Round is only ever reached through its GameSession, so
 * the default EntityRepository is enough — an empty subclass would be dead code.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_round_session_number', columns: ['game_session_id', 'number'])]
final class Round
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(enumType: RoundStatus::class)]
    public private(set) RoundStatus $status = RoundStatus::Pending;

    /** Set on the first display of the round, then never moved again. */
    #[ORM\Column(nullable: true)]
    public private(set) ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(nullable: true)]
    public private(set) ?\DateTimeImmutable $endedAt = null;

    /** Tiles revealed when the round was closed, null while it is still open. */
    #[ORM\Column(nullable: true)]
    public private(set) ?int $revealedTiles = null;

    #[ORM\Column]
    public private(set) int $score = 0;

    /** Last answer typed by the player, kept for the recap. */
    #[ORM\Column(length: 255, nullable: true)]
    public private(set) ?string $submittedAnswer = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'rounds')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public private(set) GameSession $gameSession,

        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public private(set) Game $game,

        /** Position in the session, from 1 to %app.session.rounds%. */
        #[ORM\Column]
        public private(set) int $number,
    ) {
        $gameSession->addRound($this);
    }

    /** Starts the clock. Idempotent: reloading the page must not reset the timer. */
    public function start(\DateTimeImmutable $now): void
    {
        if (null !== $this->startedAt) {
            return;
        }

        $this->startedAt = self::nextWholeSecond($now);
        $this->status = RoundStatus::InProgress;
    }

    public function recordAttempt(string $answer): void
    {
        $this->submittedAnswer = mb_substr($answer, 0, 255);
    }

    public function markFound(int $revealedTiles, int $score, \DateTimeImmutable $now): void
    {
        $this->close(RoundStatus::Found, $revealedTiles, $score, $now);
    }

    /** The player gave up before the timer ran out. */
    public function markSkipped(int $revealedTiles, \DateTimeImmutable $now): void
    {
        $this->close(RoundStatus::Skipped, $revealedTiles, 0, $now);
    }

    /** The timer ran out, whoever noticed it first. */
    public function markExpired(int $revealedTiles, \DateTimeImmutable $now): void
    {
        $this->close(RoundStatus::Failed, $revealedTiles, 0, $now);
    }

    /**
     * The tile order is derived from the identifier, so it is stable across
     * reloads and different from one round to the next. Available only once the
     * round is persisted, which is always the case when it is displayed.
     */
    public function revealSeed(): int
    {
        return $this->id ?? $this->number;
    }

    /**
     * Anchors the round on a whole second.
     *
     * Doctrine maps datetime_immutable to TIMESTAMP(0): the database drops the
     * microseconds, so the value re-read on the next request would no longer be
     * the one that rendered the page — up to a full second of drift, where the
     * grace period only tolerates 300 ms. Storing a whole second keeps memory
     * and database identical, and rounding up rather than down puts the leftover
     * fraction on the player's side.
     */
    private static function nextWholeSecond(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        $truncated = $moment->setTime(
            (int) $moment->format('G'),
            (int) $moment->format('i'),
            (int) $moment->format('s'),
        );

        return $truncated == $moment ? $moment : $truncated->modify('+1 second');
    }

    private function close(RoundStatus $status, int $revealedTiles, int $score, \DateTimeImmutable $now): void
    {
        $this->status = $status;
        $this->revealedTiles = $revealedTiles;
        $this->score = $score;
        $this->endedAt = $now;
    }
}
