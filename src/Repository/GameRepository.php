<?php

declare(strict_types=1);

namespace App\Repository;

use App\Dto\CatalogueStatistics;
use App\Entity\Game;
use App\Entity\Genre;
use App\Entity\Platform;
use App\Entity\Round;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Game> */
class GameRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Game::class);
    }

    /** COUNT(g.localImage) counts non-null rows, which is why no CASE WHEN is needed. */
    public function statistics(): CatalogueStatistics
    {
        /** @var array{total: int|string, playable: int|string} $row */
        $row = $this->createQueryBuilder('g')
            ->select('COUNT(g.id) AS total', 'COUNT(g.localImage) AS playable')
            ->getQuery()
            ->getSingleResult();

        return new CatalogueStatistics((int) $row['total'], (int) $row['playable']);
    }

    /**
     * One page of the admin catalogue, filters applied.
     *
     * The collections are joined and selected so a dozen cards do not fire two
     * lazy loads each. The filters go through MEMBER OF rather than a condition
     * on those joins: a WHERE on the joined alias would hydrate the collection
     * with the matching row alone, and a card filtered on "Action" would claim
     * the game has no other genre. MEMBER OF is a subquery, so it never touches
     * what is loaded.
     *
     * Paginator and not a bare setMaxResults: with collections joined, LIMIT 12
     * cuts through joined rows and returns fewer games than asked.
     *
     * @return Paginator<Game>
     */
    public function paginateForAdmin(
        ?Genre $genre,
        ?Platform $platform,
        ?string $search,
        int $page,
        int $perPage,
    ): Paginator {
        $builder = $this->createQueryBuilder('g')
            ->leftJoin('g.genres', 'genre')->addSelect('genre')
            ->leftJoin('g.platforms', 'platform')->addSelect('platform')
            ->orderBy('g.title', \SortDirection::Ascending);

        if (null !== $genre) {
            $builder->andWhere(':genre MEMBER OF g.genres')->setParameter('genre', $genre);
        }

        if (null !== $platform) {
            $builder->andWhere(':platform MEMBER OF g.platforms')->setParameter('platform', $platform);
        }

        if (null !== $search && '' !== $search) {
            // LOWER on both sides: PostgreSQL LIKE is case sensitive, and ILIKE
            // is not portable DQL.
            $builder->andWhere('LOWER(g.title) LIKE :search')
                ->setParameter('search', '%'.mb_strtolower($search).'%');
        }

        $query = $builder->getQuery()
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage);

        return new Paginator($query, fetchJoinCollection: true);
    }

    /**
     * How many rounds have been played on each of these games — a game with at
     * least one cannot be deleted, its rows carry the history.
     *
     * Counted once for a whole page rather than per card, which is what keeps
     * the list at two queries. It reads Round while living here because the
     * question it answers is about games.
     *
     * @param list<int> $ids
     *
     * @return array<int, int> game id => number of rounds, zero included
     */
    public function roundCountsFor(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<array{gameId: int|string, rounds: int|string}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(r.game) AS gameId', 'COUNT(r.id) AS rounds')
            ->from(Round::class, 'r')
            ->andWhere('r.game IN (:ids)')
            ->setParameter('ids', $ids)
            ->groupBy('r.game')
            ->getQuery()
            ->getResult();

        // A game nobody played has no row above, and the caller still needs its key.
        $counts = array_fill_keys($ids, 0);

        foreach ($rows as $row) {
            $counts[(int) $row['gameId']] = (int) $row['rounds'];
        }

        return $counts;
    }

    /**
     * The draw itself rules out duplicates: one row comes out of a SELECT once.
     *
     * @return list<Game>
     */
    public function pickRandom(int $count): array
    {
        // Native SQL: DQL has no RANDOM(), and shuffling in PHP would load the
        // whole table to keep five rows.
        $ids = $this->getEntityManager()->getConnection()
            ->executeQuery(
                'SELECT id FROM game WHERE local_image IS NOT NULL ORDER BY RANDOM() LIMIT :count',
                ['count' => $count],
                ['count' => ParameterType::INTEGER],
            )
            ->fetchFirstColumn();

        if ([] === $ids) {
            return [];
        }

        /** @var list<Game> $games */
        $games = $this->createQueryBuilder('g')
            ->andWhere('g.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        // The IN() query loses the random order, so restore the drawn order.
        $byId = [];
        foreach ($games as $game) {
            $byId[$game->id] = $game;
        }

        return array_map(static fn (int $id): Game => $byId[$id], $ids);
    }
}
