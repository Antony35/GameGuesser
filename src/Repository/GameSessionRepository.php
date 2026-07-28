<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\GameSession;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
}
