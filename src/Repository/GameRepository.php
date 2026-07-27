<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Game;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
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
