<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Entity\GameSession;
use App\Entity\Round;
use App\Entity\User;
use App\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * What the leaderboard promises: the best finished session of every registered
 * player, guests left out, ties sharing a rank.
 *
 * A functional test rather than a unit one because the whole point is the SQL:
 * the aggregate, the join that drops guests, and the ordering all live in the
 * database. Mocking the repository would only test the template.
 *
 * Isolation and fixtures come from DatabaseTestCase.
 */
#[CoversClass(\App\Controller\LeaderboardController::class)]
#[CoversClass(\App\Repository\GameSessionRepository::class)]
final class LeaderboardControllerTest extends DatabaseTestCase
{
    /** A single game is enough: no session is ever played here, only scored. */
    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->game] = $this->seedGames(['Un jeu']);
    }

    /** Best score first, and one line per player however many sessions they played. */
    public function testPlayersAreRankedByTheirBestSession(): void
    {
        $this->finishedSession($this->createUser('a@example.test', 'Alice'), 2400);
        $this->finishedSession($this->createUser('b@example.test', 'Bob'), 4200);
        // Carole played twice: only her best session counts, and she still shows
        // up once.
        $carole = $this->createUser('c@example.test', 'Carole');
        $this->finishedSession($carole, 900);
        $this->finishedSession($carole, 3100);

        $crawler = $this->client->request('GET', '/leaderboard');

        self::assertResponseIsSuccessful();
        $players = $crawler->filter('.leaderboard__player')->each(static fn ($node): string => $node->text());
        self::assertSame(['Bob', 'Carole', 'Alice'], $players);

        $scores = $crawler->filter('.score-badge__value')->each(static fn ($node): string => $node->text());
        self::assertSame(['4200', '3100', '2400'], $scores);
    }

    /** The whole reason guest sessions carry no user: they are out of the ranking. */
    public function testGuestSessionsAreExcluded(): void
    {
        $this->finishedSession($this->createUser('a@example.test', 'Alice'), 1000);
        $this->guestSession(5000);

        $crawler = $this->client->request('GET', '/leaderboard');

        self::assertCount(1, $crawler->filter('.leaderboard__row'), 'A guest session reached the leaderboard.');
        self::assertSame('1000', $crawler->filter('.score-badge__value')->text());
    }

    /** A session still being played has no final score yet, so it does not rank. */
    public function testUnfinishedSessionsAreExcluded(): void
    {
        $player = $this->createUser('a@example.test', 'Alice');
        $session = GameSession::forUser(new \DateTimeImmutable(), $player);
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        $this->client->request('GET', '/leaderboard');

        self::assertSelectorTextContains('.leaderboard__empty', "Personne n'a encore terminé de partie");
    }

    /** Ties share a rank, and the next player is pushed down: 1, 2, 2, 4. */
    public function testTiedPlayersShareTheirRank(): void
    {
        $this->finishedSession($this->createUser('a@example.test', 'Alice'), 5000);
        $this->finishedSession($this->createUser('b@example.test', 'Bob'), 3000);
        $this->finishedSession($this->createUser('c@example.test', 'Carole'), 3000);
        $this->finishedSession($this->createUser('d@example.test', 'David'), 1000);

        $crawler = $this->client->request('GET', '/leaderboard');

        $ranks = $crawler->filter('.leaderboard__rank')->each(static fn ($node): string => $node->text());
        self::assertSame(['1', '2', '2', '4'], $ranks);
    }

    /**
     * The line shown to a player who is not in the top.
     *
     * TOP is 20, so a 21st player is needed to push someone out — hence the loop.
     */
    public function testAPlayerOutsideTheTopSeesTheirOwnRank(): void
    {
        for ($i = 0; $i < 20; ++$i) {
            $this->finishedSession($this->createUser("top{$i}@example.test", "Top{$i}"), 5000 - $i);
        }

        $latecomer = $this->createUser('dernier@example.test', 'Dernier');
        $this->finishedSession($latecomer, 100);

        $this->client->loginUser($latecomer);
        $crawler = $this->client->request('GET', '/leaderboard');

        self::assertCount(20, $crawler->filter('tbody .leaderboard__row'));
        self::assertSame('21', $crawler->filter('tfoot .leaderboard__rank')->text());
        self::assertSame('Dernier', $crawler->filter('tfoot .leaderboard__player')->text());
    }

    /** Never having finished a session is not a rank: no line, a message instead. */
    public function testAPlayerWithoutAFinishedSessionIsNotRanked(): void
    {
        $this->finishedSession($this->createUser('a@example.test', 'Alice'), 1000);

        $this->client->loginUser($this->createUser('nouveau@example.test', 'Nouveau'));
        $crawler = $this->client->request('GET', '/leaderboard');

        self::assertCount(0, $crawler->filter('tfoot'));
        self::assertSelectorTextContains('.leaderboard__empty', "Tu n'as pas encore terminé de partie");
    }

    /** The page is public: it is what makes an account worth creating. */
    public function testTheLeaderboardIsReachableWithoutAnAccount(): void
    {
        $this->client->request('GET', '/leaderboard');

        self::assertResponseIsSuccessful();
    }

    private function createUser(string $email, string $nickname): User
    {
        $user = new User($email, $nickname);
        $user->changePassword('irrelevant-hash');

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    /** A finished session of a registered player, worth exactly $score. */
    private function finishedSession(User $user, int $score): void
    {
        $this->finish(GameSession::forUser(new \DateTimeImmutable(), $user), $score);
    }

    /** The same, played without an account: it must stay out of the ranking. */
    private function guestSession(int $score): void
    {
        $this->finish(GameSession::forGuest(new \DateTimeImmutable(), 'a-guest-http-session'), $score);
    }

    /**
     * Closes a session on $score, the way the game closes it.
     *
     * One round carrying the whole score, and markFound() rather than a value
     * written by hand: finish() sums the rounds and freezes the total, so this
     * is what makes totalScore real.
     */
    private function finish(GameSession $session, int $score): void
    {
        $now = new \DateTimeImmutable();

        $round = new Round($session, $this->game, 1);
        $round->start($now);
        $round->markFound(0, $score, $now);

        $session->finish($now);

        $this->entityManager->persist($session);
        $this->entityManager->flush();
    }
}
