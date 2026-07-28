<?php

declare(strict_types=1);

namespace App\Repository;

use App\Dto\LeaderboardEntry;
use App\Dto\SessionStatistics;
use App\Entity\GameSession;
use App\Entity\User;
use App\Enum\GameSessionStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<GameSession> */
class GameSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GameSession::class);
    }

    /**
     * Loads a session with its rounds and their games in a single query.
     *
     * Without the addSelect on the joins, rendering the recap would fire one
     * query per round and one more per game (N+1).
     */
    public function findWithRounds(int $id): ?GameSession
    {
        /** @var GameSession|null $session */
        $session = $this->createQueryBuilder('s')
            ->leftJoin('s.rounds', 'r')->addSelect('r')
            ->leftJoin('r.game', 'g')->addSelect('g')
            ->andWhere('s.id = :id')
            ->setParameter('id', $id)
            ->orderBy('r.number', 'ASC')
            ->getQuery()
            ->getOneOrNullResult();

        return $session;
    }

    /**
     * One page of a player's history, rounds included.
     *
     * Doctrine's Paginator rather than a bare setMaxResults: the rounds are
     * joined and selected, so LIMIT 10 would apply to the joined rows — ten
     * rounds, which is two sessions. The Paginator issues a first query for the
     * ids of the page, then fetches those sessions whole. fetchJoinCollection
     * is what turns that behaviour on.
     *
     * @return Paginator<GameSession>
     */
    public function paginateForUser(User $user, int $page, int $perPage): Paginator
    {
        $query = $this->createQueryBuilder('s')
            ->leftJoin('s.rounds', 'r')->addSelect('r')
            ->andWhere('s.user = :user')
            ->setParameter('user', $user)
            ->orderBy('s.startedAt', 'DESC')
            ->addOrderBy('r.number', 'ASC')
            ->getQuery()
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage);

        return new Paginator($query, fetchJoinCollection: true);
    }

    /**
     * Aggregates over the finished sessions, for the admin dashboard.
     *
     * COUNT(DISTINCT IDENTITY(s.user)) skips the null user ids on its own, so
     * guests drop out of the player count without a condition saying so — while
     * still being counted in the sessions, which they did play.
     *
     * COALESCE because an empty table makes AVG and MAX return null, and the DTO
     * takes an int and a float.
     */
    public function statistics(): SessionStatistics
    {
        /** @var array{sessions: int|string, players: int|string, averageScore: string|float, bestScore: int|string} $row */
        $row = $this->createQueryBuilder('s')
            ->select('COUNT(s.id) AS sessions', 'COUNT(DISTINCT IDENTITY(s.user)) AS players')
            ->addSelect('COALESCE(AVG(s.totalScore), 0) AS averageScore', 'COALESCE(MAX(s.totalScore), 0) AS bestScore')
            ->andWhere('s.status = :status')
            ->setParameter('status', GameSessionStatus::Finished)
            ->getQuery()
            ->getSingleResult();

        return new SessionStatistics(
            (int) $row['sessions'],
            (int) $row['players'],
            (float) $row['averageScore'],
            (int) $row['bestScore'],
        );
    }

    /**
     * Best finished session of every registered player, best first.
     *
     * One aggregate query and no sorting in PHP: the leaderboard is a GROUP BY,
     * not a findAll() the controller would rearrange. totalScore is read rather
     * than recomputed from the rounds because finish() froze it there — that is
     * the whole reason the column exists.
     *
     * The inner join on s.user is what excludes guest sessions: their user_id is
     * null, so they simply have no row to join to. Spelling out
     * "s.user IS NOT NULL" on top of it would only restate what the join does.
     *
     * @return list<LeaderboardEntry>
     */
    public function leaderboard(int $limit): array
    {
        /** @var list<array{userId: int, nickname: string, bestScore: int|string, playedSessions: int|string}> $rows */
        $rows = $this->bestScoreQuery()
            ->orderBy('bestScore', 'DESC')
            // A tie broken by nickname, so two players on the same score keep the
            // same order from one page load to the next. Without it the database
            // is free to return them in any order it likes.
            ->addOrderBy('u.nickname', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $this->withRanks($rows);
    }

    /**
     * Where a single player stands, for the line shown to someone outside the top.
     *
     * Null when they have never finished a session: they are not ranked last,
     * they are not ranked at all.
     */
    public function entryFor(User $user): ?LeaderboardEntry
    {
        /** @var array{userId: int, nickname: string, bestScore: int|string, playedSessions: int|string}|null $row */
        $row = $this->bestScoreQuery()
            ->andWhere('s.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getOneOrNullResult();

        return null === $row ? null : $this->toEntry($row, $this->rankFor((int) $row['bestScore']));
    }

    /**
     * Rank held by a player whose best score is $bestScore, ex aequo included.
     *
     * Native SQL because this counts groups, not rows: the aggregate has to sit
     * in a subquery of the FROM clause, which DQL does not allow — it only takes
     * subqueries in SELECT and WHERE.
     */
    private function rankFor(int $bestScore): int
    {
        $better = $this->getEntityManager()->getConnection()
            ->executeQuery(
                'SELECT COUNT(*) FROM ('
                    .' SELECT MAX(total_score) AS best FROM game_session'
                    .' WHERE status = :status AND user_id IS NOT NULL'
                    .' GROUP BY user_id'
                .') AS bests WHERE bests.best > :score',
                ['status' => GameSessionStatus::Finished->value, 'score' => $bestScore],
                ['score' => ParameterType::INTEGER],
            )
            ->fetchOne();

        // Everyone strictly above, plus the player themselves: the same shared
        // rank as withRanks() gives inside the top.
        return (int) $better + 1;
    }

    /**
     * The aggregate both public methods share, minus the ordering.
     *
     * Selecting u.id rather than the whole User keeps this a plain scalar query:
     * hydrating entities to display a nickname would load every player of the
     * page for nothing.
     */
    private function bestScoreQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('s')
            ->select('u.id AS userId', 'u.nickname AS nickname')
            ->addSelect('MAX(s.totalScore) AS bestScore', 'COUNT(s.id) AS playedSessions')
            ->innerJoin('s.user', 'u')
            ->andWhere('s.status = :status')
            ->setParameter('status', GameSessionStatus::Finished)
            ->groupBy('u.id');
    }

    /**
     * Turns the aggregate rows into ranked entries, ties sharing a rank: 1, 2, 2, 4.
     *
     * Computed here and not in the template, where it would be a loop.index that
     * splits ex aequo apart for no reason the reader can see. SQL could do it
     * with RANK() OVER (ORDER BY ...), but window functions are out of reach of
     * DQL, and dropping to native SQL for four lines of PHP is a bad trade.
     *
     * @param list<array{userId: int, nickname: string, bestScore: int|string, playedSessions: int|string}> $rows
     *
     * @return list<LeaderboardEntry>
     */
    private function withRanks(array $rows): array
    {
        $entries = [];
        $rank = 0;
        $previousScore = null;

        foreach ($rows as $position => $row) {
            $bestScore = (int) $row['bestScore'];

            // The rank follows the position, except on a tie where it stays put:
            // the position keeps counting, so the player after a pair of seconds
            // is fourth.
            if ($bestScore !== $previousScore) {
                $rank = $position + 1;
                $previousScore = $bestScore;
            }

            $entries[] = $this->toEntry($row, $rank);
        }

        return $entries;
    }

    /**
     * The single place where an aggregate row becomes an entry: the casts of the
     * four columns are written once, not once per query.
     *
     * @param array{userId: int, nickname: string, bestScore: int|string, playedSessions: int|string} $row
     */
    private function toEntry(array $row, int $rank): LeaderboardEntry
    {
        return new LeaderboardEntry(
            $rank,
            (int) $row['userId'],
            $row['nickname'],
            (int) $row['bestScore'],
            (int) $row['playedSessions'],
        );
    }
}
