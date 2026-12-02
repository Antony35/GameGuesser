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
 * A session has exactly one owner, a User or an HTTP session id, never both and
 * never neither. The constructor is private and the two named constructors are
 * the only way in, so the invariant cannot be broken from a caller — the voter
 * only has to read whichever one is set.
 *
 * A guest session is persisted like any other because the score has to be
 * computed server side.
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
     * cascade: persist lets the manager persist the session alone and save its
     * rounds with it.
     *
     * @var Collection<int, Round>
     */
    #[ORM\OneToMany(targetEntity: Round::class, mappedBy: 'gameSession', cascade: ['persist'])]
    #[ORM\OrderBy(['number' => \SortDirection::Ascending])]
    public private(set) Collection $rounds;

    /** The instant comes from the caller: this entity never reads the clock. */
    private function __construct(
        \DateTimeImmutable $startedAt,
        /** Owner of a session played while logged in. */
        #[ORM\ManyToOne]
        public private(set) ?User $user,
        /** Owner of a guest session: the id of their HTTP session. */
        #[ORM\Column(length: 128, nullable: true)]
        public private(set) ?string $sessionId,
    ) {
        $this->rounds = new ArrayCollection();
        $this->startedAt = $startedAt;
    }

    /** Counts for the history and the leaderboard. */
    public static function forUser(\DateTimeImmutable $startedAt, User $user): self
    {
        return new self($startedAt, $user, null);
    }

    /** Persisted all the same, but excluded from the leaderboard. */
    public static function forGuest(\DateTimeImmutable $startedAt, string $sessionId): self
    {
        return new self($startedAt, null, $sessionId);
    }

    public function addRound(Round $round): void
    {
        if (!$this->rounds->contains($round)) {
            $this->rounds->add($round);
        }
    }

    /** The round being played: the first one still open, null once all are closed. */
    public ?Round $currentRound {
        get => array_find(
            $this->rounds->toArray(),
            static fn (Round $round): bool => !$round->status->isOver(),
        );
    }

    public int $foundCount {
        get => \count(array_filter(
            $this->rounds->toArray(),
            static fn (Round $round): bool => RoundStatus::Found === $round->status,
        ));
    }

    /**
     * The single place where round scores are summed: what the play screen shows
     * as a running total, and what finish() freezes into totalScore.
     */
    public int $currentScore {
        get => array_sum(array_map(
            static fn (Round $round): int => $round->score,
            $this->rounds->toArray(),
        ));
    }

    public function round(int $number): ?Round
    {
        return array_find(
            $this->rounds->toArray(),
            static fn (Round $round): bool => $round->number === $number,
        );
    }

    /** Idempotent. */
    public function finish(\DateTimeImmutable $endedAt): void
    {
        if ($this->status->isOver()) {
            return;
        }

        $this->totalScore = $this->currentScore;
        $this->status = GameSessionStatus::Finished;
        $this->endedAt = $endedAt;
    }
}
