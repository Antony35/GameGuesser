<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\GameSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
}
