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

    /** addSelect on the joins: without it the recap is one query per round, plus one per game. */
    public function findWithRounds(int $id): ?GameSession
    {
        /** @var GameSession|null $session */
        $session = $this->createQueryBuilder('s')
            ->leftJoin('s.rounds', 'r')->addSelect('r')
            ->leftJoin('r.game', 'g')->addSelect('g')
            ->andWhere('s.id = :id')
            ->setParameter('id', $id)
            ->orderBy('r.number', \SortDirection::Ascending)
            ->getQuery()
            ->getOneOrNullResult();

        return $session;
    }

    /**
     * Paginator and not a bare setMaxResults: with the rounds joined, LIMIT 10
     * would cut through joined rows and return two sessions. fetchJoinCollection
     * is what makes it fetch the page's ids first, then those sessions whole.
     *
     * @return Paginator<GameSession>
     */
    public function paginateForUser(User $user, int $page, int $perPage): Paginator
    {
        $query = $this->createQueryBuilder('s')
            ->leftJoin('s.rounds', 'r')->addSelect('r')
            ->andWhere('s.user = :user')
            ->setParameter('user', $user)
            ->orderBy('s.startedAt', \SortDirection::Descending)
            ->addOrderBy('r.number', \SortDirection::Ascending)
            ->getQuery()
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage);

        return new Paginator($query, fetchJoinCollection: true);
    }

    /**
     * COUNT(DISTINCT IDENTITY(s.user)) skips null user ids on its own, so guests
     * leave the player count without a condition saying so — while still being
     * counted in the sessions, which they did play. COALESCE because an empty
     * table makes AVG and MAX return null.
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
     * totalScore is read and not recomputed from the rounds: finish() froze it
     * there, which is the whole reason the column exists. The inner join on
     * s.user is what excludes guests — their user_id is null, so they have no row
     * to join to.
     *
     * @return list<LeaderboardEntry>
     */
    public function leaderboard(int $limit): array
    {
        /** @var list<array{userId: int, nickname: string, bestScore: int|string, playedSessions: int|string}> $rows */
        $rows = $this->bestScoreQuery()
            ->orderBy('bestScore', \SortDirection::Descending)
            // Ties broken by nickname, so the order is stable from one page load
            // to the next rather than left to the database.
            ->addOrderBy('u.nickname', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $this->withRanks($rows);
    }

    /** Null when they never finished a session: not ranked last, not ranked at all. */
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
     * Rank held by a player scoring $bestScore, ex aequo included.
     *
     * Native SQL because this counts groups, not rows: the aggregate has to sit
     * in a FROM subquery, and DQL only takes subqueries in SELECT and WHERE.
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

        // Everyone strictly above, plus themselves: the shared rank withRanks()
        // gives inside the top.
        return (int) $better + 1;
    }

    /**
     * The aggregate both public methods share, minus the ordering. Selecting
     * u.id keeps it scalar: hydrating a User to print a nickname would load every
     * player of the page for nothing.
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
     * Ranked entries, ties sharing a rank: 1, 2, 2, 4.
     *
     * Here and not in a template, where a loop.index would split ex aequo apart.
     * RANK() OVER would do it in SQL, but window functions are out of reach of
     * DQL and native SQL is a bad trade for four lines of PHP.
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

            // The rank follows the position except on a tie, where it stays put
            // while the position keeps counting: after two seconds comes fourth.
            if ($bestScore !== $previousScore) {
                $rank = $position + 1;
                $previousScore = $bestScore;
            }

            $entries[] = $this->toEntry($row, $rank);
        }

        return $entries;
    }

    /**
     * The one place an aggregate row becomes an entry, so the four casts are
     * written once rather than once per query.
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
