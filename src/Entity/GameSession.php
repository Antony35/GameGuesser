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
 * A session has exactly one owner: a User or an HTTP session id, never both and
 * never neither. The constructor is private and the two named constructors are
 * the only way in, which makes the invariant impossible to break — the voter
 * then only has to read whichever one is set.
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

    /** Session of a logged in player: it counts for the history and the leaderboard. */
    public static function forUser(\DateTimeImmutable $startedAt, User $user): self
    {
        return new self($startedAt, $user, null);
    }

    /**
     * Session of a visitor without an account.
     *
     * Persisted all the same — the score has to be computed server side — but
     * excluded from the leaderboard, and purged after a while.
     */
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

    /**
     * The three values below are PHP 8.4 virtual properties: they are read like
     * fields, computed on every read, and carry no ORM attribute — so Doctrine
     * never sees them and no column exists for them. A trivial getter has no
     * place in this project, and that holds for computed values too.
     */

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
     * Points scored so far, recomputed from the rounds.
     *
     * The single place where round scores are summed: this is what the running
     * total of the play screen shows, and what finish() freezes into totalScore.
     */
    public int $currentScore {
        get => array_sum(array_map(
            static fn (Round $round): int => $round->score,
            $this->rounds->toArray(),
        ));
    }

    /** Takes an argument, so it stays a method. */
    public function round(int $number): ?Round
    {
        return array_find(
            $this->rounds->toArray(),
            static fn (Round $round): bool => $round->number === $number,
        );
    }

    /** Closes the session and freezes its total. Idempotent. */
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
