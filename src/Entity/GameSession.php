<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\GameSessionStatus;
use App\Enum\RoundStatus;
use App\Repository\GameSessionRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * One playthrough: a fixed number of rounds and the score they add up to.
 *
 * A guest session is persisted like any other, because the score has to be
 * computed server side. It is tied to the HTTP session id, which is all the
 * GameSessionVoter needs to keep it private.
 *
 * The state carrying properties are private(set): they only change through the
 * transition methods below, so a score can never be written without the status
 * and the timestamp that go with it.
 */
#[ORM\Entity(repositoryClass: GameSessionRepository::class)]
#[ORM\Index(name: 'idx_game_session_session_id', columns: ['session_id'])]
final class GameSession
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(enumType: GameSessionStatus::class)]
    public private(set) GameSessionStatus $status = GameSessionStatus::InProgress;

    /** Sum of the round scores, frozen when the session ends. */
    #[ORM\Column]
    public private(set) int $totalScore = 0;

    #[ORM\Column]
    public private(set) \DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    public private(set) ?\DateTimeImmutable $endedAt = null;

    /**
     * cascade: persist lets the manager persist the session alone and get its
     * rounds saved with it. orderBy keeps round 1 first whatever the insertion
     * order in the database.
     *
     * @var Collection<int, Round>
     */
    #[ORM\OneToMany(targetEntity: Round::class, mappedBy: 'gameSession', cascade: ['persist'])]
    #[ORM\OrderBy(['number' => 'ASC'])]
    public private(set) Collection $rounds;

    /**
     * Like Round, the session never reads the clock itself: the caller hands it
     * the instant. That is what lets a test state when a session started rather
     * than observe it.
     */
    public function __construct(
        \DateTimeImmutable $startedAt,
        /**
         * Owner of a guest session. Batch 4 adds the nullable User relation next
         * to it; the voter already knows about both.
         */
        #[ORM\Column(length: 128, nullable: true)]
        public private(set) ?string $sessionId = null,
    ) {
        $this->rounds = new ArrayCollection();
        $this->startedAt = $startedAt;
    }

    public function addRound(Round $round): void
    {
        if (!$this->rounds->contains($round)) {
            $this->rounds->add($round);
        }
    }

    /** The round being played: the first one still open, null once all are closed. */
    public function currentRound(): ?Round
    {
        foreach ($this->rounds as $round) {
            if (!$round->status->isOver()) {
                return $round;
            }
        }

        return null;
    }

    public function round(int $number): ?Round
    {
        foreach ($this->rounds as $round) {
            if ($round->number === $number) {
                return $round;
            }
        }

        return null;
    }

    public function foundCount(): int
    {
        return \count(array_filter(
            $this->rounds->toArray(),
            static fn (Round $round): bool => RoundStatus::Found === $round->status,
        ));
    }

    /**
     * Points scored so far, recomputed from the rounds.
     *
     * The single place where round scores are summed: this is what the running
     * total of the play screen shows, and what finish() freezes into totalScore.
     */
    public function currentScore(): int
    {
        return array_sum(array_map(
            static fn (Round $round): int => $round->score,
            $this->rounds->toArray(),
        ));
    }

    /** Closes the session and freezes its total. Idempotent. */
    public function finish(\DateTimeImmutable $endedAt): void
    {
        if ($this->status->isOver()) {
            return;
        }

        $this->totalScore = $this->currentScore();
        $this->status = GameSessionStatus::Finished;
        $this->endedAt = $endedAt;
    }
}
