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

    /** Number of games that own a cover, hence usable in a round. */
    public function countPlayable(): int
    {
        return (int) $this->createQueryBuilder('g')
            ->select('COUNT(g.id)')
            ->andWhere('g.localImage IS NOT NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Catalogue counts for the admin dashboard, in a single aggregate.
     *
     * COUNT(g.localImage) counts the rows where the column is not null — SQL
     * semantics, and the reason no CASE WHEN is needed to tell the playable
     * games from the others.
     */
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
     * The two collections are joined and selected so that rendering a dozen
     * cards does not fire two lazy loads per card. The filters, on the other
     * hand, go through MEMBER OF rather than a condition on those joins: a
     * WHERE on the joined alias would hydrate the collection with the matching
     * row only, and a card filtered on "Action" would claim the game has no
     * other genre. MEMBER OF is a subquery, so it never touches what is loaded.
     *
     * Paginator, not a bare setMaxResults: with collections joined, LIMIT 12
     * would cut through the joined rows and return fewer games than asked.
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
            ->orderBy('g.title', 'ASC');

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
     * How many rounds have been played on each of these games.
     *
     * A game with at least one round cannot be deleted: its rows carry the
     * history of finished sessions. Counting once for a whole page rather than
     * asking per card is what keeps the list at two queries.
     *
     * The query reads Round while living in GameRepository because the question
     * it answers is about games: "has this one been played yet".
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

        // Pre-filled with zeros: a game nobody played has no row above, and the
        // caller must still find its key.
        $counts = array_fill_keys($ids, 0);

        foreach ($rows as $row) {
            $counts[(int) $row['gameId']] = (int) $row['rounds'];
        }

        return $counts;
    }

    /**
     * Random pick of playable games, used to build the rounds of a session.
     *
     * The draw itself guarantees the absence of duplicates: one row can only come
     * out once of a single SELECT.
     *
     * @return list<Game>
     */
    public function pickRandom(int $count): array
    {
        // Native SQL: DQL has no RANDOM(), and shuffling in PHP would mean loading
        // the whole table to keep five rows. ORDER BY RANDOM() is PostgreSQL syntax.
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
