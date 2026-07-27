<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The two rules this project is built around, checked end to end rather than
 * trusted: the title never reaches the HTML, and a session belongs to one
 * visitor only.
 *
 * A unit test cannot prove either of them — the first one is about what the
 * rendered page contains, the second about the firewall and the voter working
 * together.
 *
 * No dama/doctrine-test-bundle: setUp opens a transaction and tearDown rolls it
 * back, which is the same trick in six lines and one dependency less.
 */
#[CoversClass(\App\Controller\PlayController::class)]
final class PlayControllerTest extends WebTestCase
{
    /** @var list<string> */
    private const array TITLES = [
        'Hades',
        'Celeste',
        'Stardew Valley',
        'Hollow Knight',
        'Disco Elysium',
    ];

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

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
        $this->seedCatalogue();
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
     * The whole point of the proxy route, the scalar-only template scope and the
     * DTO: at no moment before the round closes does the answer exist in the page.
     */
    public function testTheTitleToGuessNeverReachesTheHtml(): void
    {
        $this->client->request('GET', '/play/'.$this->startSession().'/round/1');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();

        foreach (self::TITLES as $title) {
            self::assertStringNotContainsString($title, $html, \sprintf('"%s" leaked into the round page.', $title));
        }
    }

    /** Changing {session} in the URL must not hand over somebody else's game. */
    public function testASessionIsUnreachableFromAnotherVisitor(): void
    {
        $url = '/play/'.$this->startSession().'/round/1';

        // Emptying the cookie jar is what turns this client into another visitor:
        // no session cookie means another HTTP session id, which is the only thing
        // the voter has to identify a guest.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $url);

        // 403 and not 401: they are not missing a login, they are not the owner.
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
    }

    /** Starting a session is a POST: Turbo prefetches links, and would create ghost sessions. */
    public function testASessionCannotBeStartedWithAGet(): void
    {
        $this->client->request('GET', '/play');

        self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode());
    }

    /** Only the round in progress is reachable; anything else lands back on it. */
    public function testJumpingAheadRedirectsToTheRoundInProgress(): void
    {
        $sessionId = $this->startSession();

        $this->client->request('GET', '/play/'.$sessionId.'/round/4');

        self::assertResponseRedirects('/play/'.$sessionId.'/round/1');
    }

    /** The recap is only reachable once every round is closed. */
    public function testTheResultScreenSendsBackAnUnfinishedSession(): void
    {
        $sessionId = $this->startSession();

        $this->client->request('GET', '/play/'.$sessionId.'/result');

        self::assertResponseRedirects('/play/'.$sessionId.'/round/1');
    }

    /** Starts a game the way the home page does, and returns the session id. */
    private function startSession(): int
    {
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->selectButton('Jouer')->form());

        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');

        self::assertSame(1, preg_match('#/play/(\d+)/round/1#', $location, $matches), 'Starting a game lands on round 1.');

        return (int) $matches[1];
    }

    /**
     * Five playable games. localImage is set because pickRandom() filters on it,
     * but no file is needed: these tests never call the cover route.
     */
    private function seedCatalogue(): void
    {
        foreach (self::TITLES as $index => $title) {
            $slug = 'test-game-'.$index;
            $game = new Game($title, $slug);
            $game->localImage = $slug.'.jpg';

            $this->entityManager->persist($game);
        }

        $this->entityManager->flush();
    }
}
