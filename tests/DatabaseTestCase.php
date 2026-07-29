<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Game;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Base class of every functional test that writes to the database.
 *
 * No dama/doctrine-test-bundle: setUp opens a transaction and tearDown rolls it
 * back, which is the same trick in six lines and one dependency less. It lived
 * copied in three test classes until this one was extracted — the day the
 * isolation strategy changes, it now changes once.
 */
abstract class DatabaseTestCase extends WebTestCase
{
    /**
     * The smallest catalogue a session can be drawn from: exactly
     * %app.session.rounds% playable games.
     *
     * @var list<string>
     */
    protected const array TITLES = ['Hades', 'Celeste', 'Stardew Valley', 'Hollow Knight', 'Disco Elysium'];

    /** The password every account created by createUser() is given. */
    protected const string PASSWORD = 'un-mot-de-passe';

    protected KernelBrowser $client;
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        // By default the kernel is rebooted between two requests, which hands the
        // next one a brand new connection — one that cannot see the rows written
        // inside the transaction below. Keeping the container alive is what makes
        // the rollback strategy work at all.
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->beginTransaction();

        // login_throttling counts in a cache, which the rollback below cannot
        // reach: a test burning five attempts would throttle the next one.
        // Pointing the pool at an ArrayAdapter does not work either — pools carry
        // kernel.reset, so in debug mode it is emptied between two requests of
        // the same test, and nothing would ever be throttled.
        $limiterCache = self::getContainer()->get('cache.rate_limiter');

        if ($limiterCache instanceof CacheItemPoolInterface) {
            $limiterCache->clear();
        }
    }

    protected function tearDown(): void
    {
        $connection = $this->entityManager->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Playable games, one per title.
     *
     * localImage is set because pickRandom() filters on it, but no file is
     * needed: no test here calls the cover route.
     *
     * @param list<string> $titles
     *
     * @return list<Game>
     */
    protected function seedGames(array $titles = self::TITLES): array
    {
        $games = [];

        foreach ($titles as $index => $title) {
            $slug = 'test-game-'.$index;
            $game = new Game($title, $slug);
            $game->localImage = $slug.'.jpg';

            $this->entityManager->persist($game);
            $games[] = $game;
        }

        $this->entityManager->flush();

        return $games;
    }

    /**
     * An account, hashed password included.
     *
     * Hashed and not written straight into the column: the login tests submit
     * the real form, so the value has to be what the hasher would produce. The
     * test environment lowers the cost of the algorithm, which is what keeps
     * this affordable.
     */
    protected function createUser(string $email, string $nickname, bool $admin = false): User
    {
        $user = new User($email, $nickname);
        $user->changePassword(
            self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD),
        );

        if ($admin) {
            $user->promoteToAdmin();
        }

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    /**
     * Starts a game the way the home page does, follows the redirect, and
     * returns the session id.
     *
     * Following it matters: the round only starts its clock when it is first
     * displayed.
     */
    protected function startSession(): int
    {
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->selectButton('Jouer')->form());

        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');

        self::assertSame(1, preg_match('#/play/(\d+)/round/1#', $location, $matches), 'Starting a game lands on round 1.');

        $this->client->request('GET', $location);

        return (int) $matches[1];
    }
}
