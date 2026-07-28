<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\AdminImportController;
use App\Dto\RawgImportInput;
use App\Form\RawgImportType;
use App\Repository\GameRepository;
use App\Service\CoverDownloader;
use App\Service\CoverStorage;
use App\Service\Rawg\RawgClient;
use App\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The web face of the import.
 *
 * RAWG is swapped out in the container rather than called: a functional test
 * must not depend on a third party being up, nor spend a free-plan quota on
 * every run. Replacing RawgClient — a service both the controller and
 * GameImportService receive — is enough to cut the network in one move.
 */
#[CoversClass(AdminImportController::class)]
#[CoversClass(RawgImportType::class)]
final class AdminImportControllerTest extends DatabaseTestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** @var list<string> */
    private array $writtenCovers = [];

    protected function tearDown(): void
    {
        $covers = self::getContainer()->get(CoverStorage::class);

        foreach ($this->writtenCovers as $filename) {
            $covers->remove($filename);
        }

        parent::tearDown();
    }

    /** The ^/admin rule of security.yaml, which is the only access control here. */
    public function testAPlayerWithoutTheAdminRoleIsRefused(): void
    {
        $this->client->loginUser($this->createUser('joueur@example.test', 'Joueur'));
        $this->client->request('GET', '/admin/import');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAnAdminSeesTheFilterListsRawgAdvertises(): void
    {
        $this->fakeRawg();
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', '/admin/import');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.admin__title', 'Importer depuis RAWG');
        self::assertGreaterThan(0, $crawler->filter('select#rawg_import_genre option:contains("Action")')->count());
        self::assertGreaterThan(0, $crawler->filter('select#rawg_import_platform option:contains("PC")')->count());
    }

    /** The same service the console command calls, reached through a form. */
    public function testSubmittingTheFormFillsTheCatalogue(): void
    {
        $this->fakeRawg();
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', '/admin/import');
        $form = $crawler->selectButton("Lancer l'import")->form([
            'rawg_import[limit]' => 1,
            'rawg_import[genre]' => 'action',
        ]);

        $this->client->submit($form);

        self::assertResponseRedirects('/admin/games');

        $game = self::getContainer()->get(GameRepository::class)->findOneBy(['slug' => 'grand-theft-auto-v']);

        self::assertNotNull($game, 'The imported game reached the catalogue.');
        self::assertSame(3498, $game->rawgId);

        if (null !== $game->localImage) {
            $this->writtenCovers[] = $game->localImage;
        }
    }

    /**
     * The per-import ceiling, which exists only on the web side.
     *
     * It is carried by a validation group rather than by a second DTO, so this
     * test is what proves the group is actually switched on — without it, the
     * constraint would sit on RawgImportInput doing nothing at all.
     */
    public function testTheWebFormRefusesMoreThanOnePageWorthOfGames(): void
    {
        $this->fakeRawg();
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', '/admin/import');
        $form = $crawler->selectButton("Lancer l'import")->form([
            'rawg_import[limit]' => RawgImportInput::WEB_MAX_LIMIT + 1,
        ]);

        $this->client->submit($form);

        // 422, not a redirect: the Twig Bridge listener answers an invalid
        // submitted form with Unprocessable Entity.
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertCount(0, self::getContainer()->get(GameRepository::class)->findBy(['rawgId' => 3498]));
    }

    /** RAWG being down is a page that says so, not a 500. */
    public function testAnUnreachableRawgStillRendersThePage(): void
    {
        $this->fakeRawg(new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused'])));
        $this->loginAsAdmin();

        $this->client->request('GET', '/admin/import');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.admin-form__notice--warning');
    }

    private function loginAsAdmin(): void
    {
        $this->client->loginUser($this->createUser('admin@example.test', 'Admin', admin: true));
    }

    /**
     * Puts a RawgClient wired to canned responses in the container, along with a
     * cover downloader that never leaves the machine.
     *
     * Both are replaced before the first request, so the controller and the
     * import service are built around them.
     */
    private function fakeRawg(?MockHttpClient $http = null): void
    {
        $container = self::getContainer();

        $container->set(RawgClient::class, new RawgClient(
            $http ?? new MockHttpClient(self::cannedResponses(...)),
            new ArrayAdapter(),
            new NullLogger(),
        ));

        $container->set(CoverDownloader::class, new CoverDownloader(
            new MockHttpClient(static fn (): MockResponse => new MockResponse((string) base64_decode(self::PNG, true))),
            $container->get(CoverStorage::class),
            new NullLogger(),
        ));
    }

    /** Routes each call to the payload its endpoint would return. */
    private static function cannedResponses(string $method, string $url): MockResponse
    {
        $results = match (true) {
            str_contains($url, '/genres') => [['id' => 4, 'slug' => 'action', 'name' => 'Action']],
            str_contains($url, '/platforms') => [['id' => 4, 'slug' => 'pc', 'name' => 'PC']],
            default => [[
                'id' => 3498,
                'slug' => 'grand-theft-auto-v',
                'name' => 'Grand Theft Auto V',
                'released' => '2013-09-17',
                'background_image' => 'https://media.rawg.io/media/games/cover.jpg',
                'genres' => [['id' => 4, 'name' => 'Action']],
                'platforms' => [['platform' => ['id' => 4, 'name' => 'PC']]],
            ]],
        };

        return new MockResponse(
            json_encode(['count' => \count($results), 'next' => null, 'results' => $results], \JSON_THROW_ON_ERROR),
            ['response_headers' => ['content-type' => 'application/json']],
        );
    }
}
