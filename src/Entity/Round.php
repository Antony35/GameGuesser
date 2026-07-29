<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\RoundStatus;
use Doctrine\ORM\Mapping as ORM;

/**
 * One game to guess inside a session.
 *
 * $startedAt anchors the whole anti-cheat model: the revealed tiles and the
 * score are recomputed from it on every submission, never read from the browser.
 *
 * The transitions are methods and not setters because each writes three fields
 * at once — a score can never be recorded without closing the round.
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

    /** Idempotent: reloading the page must not reset the timer. */
    public function start(\DateTimeImmutable $now): void
    {
        if (null !== $this->startedAt) {
            return;
        }

        $this->startedAt = self::nextWholeSecond($now);
        $this->status = RoundStatus::InProgress;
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
     * Seeds the tile order, so a reload shows the same partial image and no two
     * rounds fall the same way. Falls back on the number before persistence.
     */
    public function revealSeed(): int
    {
        return $this->id ?? $this->number;
    }

    /**
     * Anchors the round on a whole second.
     *
     * Doctrine maps datetime_immutable to TIMESTAMP(0), so the database drops the
     * microseconds and the value re-read next request would no longer be the one
     * that rendered the page — up to a full second of drift, where the grace
     * period tolerates 300 ms. Rounding up puts the leftover fraction on the
     * player's side.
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
