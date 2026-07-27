<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Game;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
     * Random pick of playable games, used to build the rounds of a session.
     *
     * @param list<int> $excludedIds games already drawn in the same session
     *
     * @return list<Game>
     */
    public function pickRandom(int $count, array $excludedIds = []): array
    {
        // Native SQL: DQL has no RANDOM(), and shuffling in PHP would mean loading
        // the whole table to keep five rows. ORDER BY RANDOM() is PostgreSQL syntax.
        $sql = 'SELECT id FROM game WHERE local_image IS NOT NULL';
        $parameters = ['count' => $count];

        if ([] !== $excludedIds) {
            $sql .= ' AND id NOT IN (:excluded)';
            $parameters['excluded'] = $excludedIds;
        }

        $sql .= ' ORDER BY RANDOM() LIMIT :count';

        $ids = $this->getEntityManager()->getConnection()
            ->executeQuery($sql, $parameters, [
                'excluded' => \Doctrine\DBAL\ArrayParameterType::INTEGER,
                'count' => \Doctrine\DBAL\ParameterType::INTEGER,
            ])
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

    /** @return list<Game> */
    public function findAllWithRelations(): array
    {
        /** @var list<Game> $games */
        $games = $this->createQueryBuilder('g')
            // addSelect on the joins avoids one extra query per game (N+1) when
            // the template iterates over genres and platforms.
            ->leftJoin('g.genres', 'genre')->addSelect('genre')
            ->leftJoin('g.platforms', 'platform')->addSelect('platform')
            ->orderBy('g.title', 'ASC')
            ->getQuery()
            ->getResult();

        return $games;
    }
}
