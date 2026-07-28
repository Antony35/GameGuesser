<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Entity\Genre;
use App\Entity\Platform;
use App\Service\CoverStorage;
use App\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpFoundation\Response;

/**
 * What batch 6 has to prove.
 *
 * Three rules, in order of importance: the section is closed to anyone without
 * ROLE_ADMIN, a game carrying played rounds cannot be deleted, and filtering the
 * catalogue does not amputate what the cards display — the MEMBER OF trap, which
 * a WHERE on the joined alias would have walked straight into.
 *
 * Covers are written to var/covers/ for real here, since the point is that the
 * upload lands somewhere. The transaction rolls the rows back, not the files, so
 * tearDown cleans them up by hand.
 */
#[CoversClass(\App\Controller\AdminGameController::class)]
#[CoversClass(\App\Controller\AdminDashboardController::class)]
#[CoversClass(\App\Form\GameFormType::class)]
#[CoversClass(\App\Service\GameCoverManager::class)]
#[CoversClass(\App\Twig\Components\GameCard::class)]
final class AdminGameControllerTest extends DatabaseTestCase
{
    /** 1x1 PNG, the smallest thing guessExtension() still recognises as an image. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private CoverStorage $covers;

    /** @var list<string> */
    private array $writtenCovers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->covers = self::getContainer()->get(CoverStorage::class);
        $this->seedGames();
    }

    protected function tearDown(): void
    {
        foreach ($this->writtenCovers as $filename) {
            $this->covers->remove($filename);
        }

        parent::tearDown();
    }

    /** A visitor is missing a login, so the firewall sends them to the form. */
    public function testTheAdminSectionSendsAVisitorToTheLoginForm(): void
    {
        $this->client->request('GET', '/admin');

        self::assertResponseRedirects('http://localhost/login');
    }

    /**
     * A logged in player is not missing a login, they are missing a role: 403.
     *
     * Every route of the section is checked at once, because none of them
     * carries an access attribute of its own — the single ^/admin rule of
     * security.yaml answers for all of them.
     */
    public function testEveryAdminRouteIsForbiddenToAPlainPlayer(): void
    {
        $game = $this->entityManager->getRepository(Game::class)->findOneBy([]);
        self::assertInstanceOf(Game::class, $game);

        $this->client->loginUser($this->createUser('joueur@example.test', 'Joueur'));

        foreach ([
            '/admin',
            '/admin/games',
            '/admin/games/new',
            '/admin/games/'.$game->id.'/edit',
            '/admin/games/'.$game->id.'/cover',
        ] as $url) {
            $this->client->request('GET', $url);

            self::assertSame(
                Response::HTTP_FORBIDDEN,
                $this->client->getResponse()->getStatusCode(),
                \sprintf('%s answered something else than a 403.', $url),
            );
        }
    }

    public function testTheDashboardCountsTheCatalogueAndTheSessions(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        // Five playable games seeded, none without a cover.
        self::assertSame('5', $crawler->filter('.stat__value')->eq(0)->text());
        self::assertSame('5', $crawler->filter('.stat__value')->eq(1)->text());
        self::assertSame('0', $crawler->filter('.stat__value')->eq(2)->text());
    }

    public function testTheCatalogueListsOneCardPerGame(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/games');

        self::assertResponseIsSuccessful();
        self::assertCount(\count(self::TITLES), $crawler->filter('.game-card'));
    }

    /**
     * The reason the filters go through MEMBER OF.
     *
     * Filtering on one genre with a condition on the joined alias would hydrate
     * the collection with that genre alone, and the card would claim the game
     * has no other. The subquery leaves the loaded collections untouched.
     */
    public function testFilteringOnAGenreKeepsTheOtherTagsOnTheCard(): void
    {
        $action = new Genre('Action');
        $roguelike = new Genre('Roguelike');
        $pc = new Platform('PC');

        $game = new Game('Jeu Multi Genres', 'jeu-multi-genres');
        $game->localImage = 'jeu-multi-genres.png';
        $game->addGenre($action);
        $game->addGenre($roguelike);
        $game->addPlatform($pc);

        foreach ([$action, $roguelike, $pc, $game] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/games?genre='.$action->id);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.game-card'), 'The genre filter let another game through.');
        self::assertCount(2, $crawler->filter('.game-card .tag--genre'), 'The filtered join swallowed a genre.');
    }

    /**
     * The title search, submitted exactly the way the form does it.
     *
     * The empty genre= and platform= are the whole point of this test: the
     * "Tous" option posts an empty value, and without FILTER_NULL_ON_FAILURE on
     * the two integer parameters, MapQueryParameter turned every filtered
     * request into a 404. Typing a title looked like "the filter does nothing".
     */
    public function testSearchingOnATitleNarrowsTheListDownToIt(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/games?q=hades&genre=&platform=');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.game-card'));
        self::assertSelectorTextContains('.game-card__title', 'Hades');
    }

    /** The search ignores case and accents-free partial input. */
    public function testTheSearchIsCaseInsensitive(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/games?q=STARDEW');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.game-card'));
    }

    /** An id pointing at nothing drops the filter instead of raising a 404. */
    public function testAnUnknownGenreIdShowsTheWholeCatalogue(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/games?genre=987654');

        self::assertResponseIsSuccessful();
        self::assertCount(\count(self::TITLES), $crawler->filter('.game-card'));
    }

    public function testCreatingAGameStoresItsCoverAndDerivesItsSlug(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/games/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Ajouter le jeu')->form([
            'game_form[title]' => 'Le Jeu Du Test',
            'game_form[releaseYear]' => '2021',
        ]);
        $cover = $form['game_form[cover]'];
        // The assertion is what tells the reader — and the analyser — that this
        // field is an upload and not a plain input.
        self::assertInstanceOf(FileFormField::class, $cover);
        $cover->upload($this->pngFile());
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/games');

        $game = $this->entityManager->getRepository(Game::class)->findOneBy(['slug' => 'le-jeu-du-test']);
        self::assertInstanceOf(Game::class, $game);
        self::assertSame(2021, $game->releaseYear);

        // Named after the slug and after the real type of the file, not after
        // the .jpg the browser announced.
        self::assertSame('le-jeu-du-test.png', $game->localImage);
        $this->writtenCovers[] = 'le-jeu-du-test.png';
        self::assertTrue($this->covers->exists('le-jeu-du-test.png'), 'The upload never reached var/covers/.');
        self::assertTrue($game->playable);
    }

    /**
     * UniqueEntity on the slug, surfaced under the title field.
     *
     * Without it PostgreSQL would answer with a 500 from its unique index.
     */
    public function testCreatingAGameWhoseTitleIsAlreadyTakenIsRefused(): void
    {
        // A game whose slug really is the one the form would derive: the seeded
        // catalogue uses artificial slugs, so it would collide on nothing.
        $this->entityManager->persist(new Game('Jeu En Double', 'jeu-en-double'));
        $this->entityManager->flush();

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/games/new');

        $this->client->submit($crawler->selectButton('Ajouter le jeu')->form([
            'game_form[title]' => 'Jeu En Double',
        ]));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.admin-form', 'Un jeu portant ce titre existe déjà.');
        self::assertCount(\count(self::TITLES) + 1, $this->entityManager->getRepository(Game::class)->findAll());
    }

    /** Renaming a game leaves its slug, hence its cover file, where they are. */
    public function testEditingATitleDoesNotMoveTheSlug(): void
    {
        $game = $this->entityManager->getRepository(Game::class)->findOneBy(['title' => self::TITLES[0]]);
        self::assertInstanceOf(Game::class, $game);
        $slug = $game->slug;

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/games/'.$game->id.'/edit');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->selectButton('Enregistrer')->form([
            'game_form[title]' => 'Un Titre Corrigé',
        ]));

        self::assertResponseRedirects('/admin/games');

        $reloaded = $this->reload($game);
        self::assertSame('Un Titre Corrigé', $reloaded->title);
        self::assertSame($slug, $reloaded->slug);
    }

    /**
     * The rule of the batch: history wins over housekeeping.
     *
     * Checked on the server and not only in the card, so a hand-made POST cannot
     * take five rounds down with a game.
     */
    public function testAGameThatHasBeenPlayedCannotBeDeleted(): void
    {
        // Every seeded game gets a round out of this.
        $this->startSession();

        $game = $this->entityManager->getRepository(Game::class)->findOneBy(['title' => self::TITLES[0]]);
        self::assertInstanceOf(Game::class, $game);

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/games');

        self::assertCount(0, $crawler->filter('.game-card form[action$="/delete"]'), 'A delete button was offered on a played game.');

        $this->submitAction('/admin/games/'.$game->id.'/delete');

        self::assertResponseRedirects('/admin/games');
        self::assertNotNull($this->entityManager->getRepository(Game::class)->find($game->id));
    }

    public function testAGameNobodyPlayedIsDeletedAlongWithItsCoverFile(): void
    {
        $this->covers->write('jeu-neuf.png', (string) base64_decode(self::PNG, true));
        $this->writtenCovers[] = 'jeu-neuf.png';

        $game = new Game('Jeu Neuf', 'jeu-neuf');
        $game->localImage = 'jeu-neuf.png';
        $this->entityManager->persist($game);
        $this->entityManager->flush();

        $this->loginAsAdmin();
        $this->submitAction('/admin/games/'.$game->id.'/delete');

        self::assertResponseRedirects('/admin/games');
        self::assertNull($this->entityManager->getRepository(Game::class)->find($game->id));
        self::assertFalse($this->covers->exists('jeu-neuf.png'), 'The row is gone but its file stayed behind.');
    }

    /** The way out for a game that cannot be deleted: no cover, no draw. */
    public function testRemovingTheCoverTakesTheGameOutOfTheDraw(): void
    {
        $this->startSession();

        $game = $this->entityManager->getRepository(Game::class)->findOneBy(['title' => self::TITLES[0]]);
        self::assertInstanceOf(Game::class, $game);

        $this->loginAsAdmin();
        $this->submitAction('/admin/games/'.$game->id.'/cover/remove');

        self::assertResponseRedirects('/admin/games');

        $reloaded = $this->reload($game);
        self::assertNull($reloaded->localImage);
        self::assertFalse($reloaded->playable);
    }

    /** Only an admin may look at a cover outside a round of their own. */
    public function testTheCoverRouteServesTheFileToAnAdmin(): void
    {
        $this->covers->write('avec-fichier.png', (string) base64_decode(self::PNG, true));
        $this->writtenCovers[] = 'avec-fichier.png';

        $game = new Game('Avec Fichier', 'avec-fichier');
        $game->localImage = 'avec-fichier.png';
        $this->entityManager->persist($game);
        $this->entityManager->flush();

        $this->loginAsAdmin();
        $this->client->request('GET', '/admin/games/'.$game->id.'/cover');

        self::assertResponseIsSuccessful();
        // No shared cache may keep a copy, even inside the admin panel.
        self::assertStringContainsString('private', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * Reads a game back from the database.
     *
     * The client resets the container's services between two requests, and the
     * EntityManager is one of them: it is cleared, so the instance the test
     * still holds is detached and frozen on the values it had before the POST.
     * Asserting on it would prove nothing. clear() and a fresh find() force a
     * real SELECT — which is what the assertion is about anyway: what landed in
     * the database, not what an object in memory says.
     */
    private function reload(Game $game): Game
    {
        $id = $game->id;
        $this->entityManager->clear();

        $reloaded = $this->entityManager->getRepository(Game::class)->find($id);
        self::assertInstanceOf(Game::class, $reloaded);

        return $reloaded;
    }

    private function loginAsAdmin(): void
    {
        $this->client->loginUser($this->createUser('chef@example.test', 'Chef', admin: true));
    }

    /**
     * Posts to an action whose only form lives inside a card, CSRF token
     * included — the same stateless "submit" token every other POST of the
     * project uses.
     */
    private function submitAction(string $url): void
    {
        $crawler = $this->client->request('GET', '/admin/games');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', $url, ['_csrf_token' => $token]);
    }

    /** A real PNG on disk, which is what a FileFormField uploads. */
    private function pngFile(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cover').'.png';
        file_put_contents($path, (string) base64_decode(self::PNG, true));

        return $path;
    }
}
