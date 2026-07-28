<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Config\GameRules;
use App\Service\CoverStorage;
use App\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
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
 * Isolation, catalogue and startSession() come from DatabaseTestCase.
 */
#[CoversClass(\App\Controller\PlayController::class)]
final class PlayControllerTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedGames();
    }

    /**
     * The cover proxy: a neutral URL, a neutral file name, and a cache that is
     * never shared.
     *
     * The covers are the one place where the answer is written on disk, so the
     * response must give away neither the slug nor a copy a shared proxy could
     * hand to the next visitor. The headers now come from #[Cache] rather than
     * from setters on the response, which is exactly why this is checked.
     */
    public function testTheCoverIsServedPrivatelyAndUnderANeutralName(): void
    {
        $storage = self::getContainer()->get(CoverStorage::class);

        foreach ($this->coverFilenames() as $filename) {
            $storage->write($filename, 'not-a-real-jpeg');
        }

        try {
            $this->client->request('GET', '/play/'.$this->startSession().'/round/1/image');

            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Disposition', 'inline; filename=cover.jpg');

            $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
            self::assertStringContainsString('private', $cacheControl, 'A shared cache could serve this cover to another visitor.');
            self::assertStringContainsString('max-age=3600', $cacheControl);
        } finally {
            foreach ($this->coverFilenames() as $filename) {
                $storage->remove($filename);
            }
        }
    }

    /**
     * The catalogue names its covers after the seeded slugs; which of the five
     * the round drew is unknown here, so all of them are written.
     *
     * @return list<string>
     */
    private function coverFilenames(): array
    {
        return array_map(
            static fn (int $index): string => 'test-game-'.$index.'.jpg',
            range(0, \count(self::TITLES) - 1),
        );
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

    /**
     * The grid is a Twig Component now, and it counts its own tiles.
     *
     * Worth pinning down: nothing in the template says 25 any more, so a broken
     * component would silently render a grid of zero tile and the page would
     * still answer 200.
     */
    public function testTheRevealGridHoldsAsManyTilesAsTheRules(): void
    {
        $crawler = $this->client->request('GET', '/play/'.$this->startSession().'/round/1');

        $rules = self::getContainer()->get(GameRules::class);
        self::assertCount($rules->roundTiles, $crawler->filter('.cover__grid .tile'));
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

    /**
     * The debt batch 4 introduced, now closed.
     *
     * A bad CSRF token raises an AuthenticationException, and the form_login
     * entry point answered every one of those with a redirect to /login. The
     * fetch() in reveal_controller.js followed it, got the login page with a
     * 200, and died on response.json(). JsonAwareEntryPoint reads the Accept
     * header the same fetch() already sends.
     */
    public function testAnAnswerSentWithABadTokenGetsJsonAndNotTheLoginPage(): void
    {
        $sessionId = $this->startSession();

        $this->client->request(
            'POST',
            '/play/'.$sessionId.'/round/1/answer',
            ['_csrf_token' => 'pas-un-jeton', 'answer' => 'celeste'],
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        );

        $response = $this->client->getResponse();

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertJson((string) $response->getContent());
    }

    /** The recap is only reachable once every round is closed. */
    public function testTheResultScreenSendsBackAnUnfinishedSession(): void
    {
        $sessionId = $this->startSession();

        $this->client->request('GET', '/play/'.$sessionId.'/result');

        self::assertResponseRedirects('/play/'.$sessionId.'/round/1');
    }
}
