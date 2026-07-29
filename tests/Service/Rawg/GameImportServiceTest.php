<?php

declare(strict_types=1);

namespace App\Tests\Service\Rawg;

use App\Dto\RawgImportInput;
use App\Entity\Game;
use App\Entity\Genre;
use App\Entity\Platform;
use App\Exception\UnknownRawgFilterException;
use App\Repository\GameRepository;
use App\Service\CoverDownloader;
use App\Service\CoverStorage;
use App\Service\Rawg\GameImportService;
use App\Service\Rawg\RawgClient;
use App\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * What batch 7 has to prove.
 *
 * The rules under test, in order of importance: an import never duplicates a
 * game, never overwrites what is already stored, and never lets an unplayable
 * game into the catalogue.
 *
 * A real database — the deduplication is queries, and a mocked repository would
 * only prove the mock was configured right. RAWG and the cover CDN, on the other
 * hand, are MockHttpClient: the test states what the API returns, including the
 * awkward shapes real traffic rarely produces on demand.
 */
#[CoversClass(GameImportService::class)]
final class GameImportServiceTest extends DatabaseTestCase
{
    /** 1x1 PNG, small enough to inline and real enough for finfo. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private CoverStorage $covers;

    /** @var list<string> */
    private array $writtenCovers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->covers = self::getContainer()->get(CoverStorage::class);
    }

    protected function tearDown(): void
    {
        // The transaction rolls the rows back, not the files.
        foreach ($this->writtenCovers as $filename) {
            $this->covers->remove($filename);
        }

        parent::tearDown();
    }

    public function testAnUnknownGameIsCreatedWithEverythingItNeeds(): void
    {
        $result = $this->importer([
            self::page([self::rawgGame(
                3498,
                'grand-theft-auto-v',
                'Grand Theft Auto V',
                genres: [['id' => 4, 'name' => 'Action']],
                platforms: [['id' => 4, 'name' => 'PC']],
            )]),
        ])->import($this->input());

        self::assertSame(1, $result->created);

        $game = $this->game('grand-theft-auto-v');

        self::assertNotNull($game);
        self::assertSame('Grand Theft Auto V', $game->title);
        self::assertSame(3498, $game->rawgId);
        self::assertSame(2013, $game->releaseYear);
        self::assertTrue($game->playable, 'A cover was downloaded, so the game can be drawn.');
        self::assertSame(['Action'], array_map(static fn (Genre $g): string => $g->name, $game->genres->toArray()));
        // platforms[] wraps each entry in a {platform: {...}} envelope; reading
        // it flat would have yielded an empty collection here.
        self::assertCount(1, $game->platforms);
    }

    /** A game nobody can see is a game nobody can guess. */
    public function testAGameWithoutACoverIsLeftOut(): void
    {
        $result = $this->importer([
            self::page([self::rawgGame(1, 'no-art', 'No Art', image: null)]),
        ])->import($this->input());

        self::assertSame(0, $result->created);
        self::assertSame(1, $result->rejected);
        self::assertNull($this->game('no-art'));
    }

    /** Same outcome when RAWG advertises a cover the CDN will not serve. */
    public function testAGameWhoseCoverCannotBeDownloadedIsLeftOut(): void
    {
        $result = $this->importer([self::page([self::rawgGame(1, 'gone', 'Gone')])], coversAvailable: false)
            ->import($this->input());

        self::assertSame(1, $result->rejected);
        self::assertNull($this->game('gone'));
    }

    public function testAGameAlreadyImportedIsNotImportedTwice(): void
    {
        $this->existingGame('portal', 'Portal', rawgId: 13536);

        $result = $this->importer([
            self::page([self::rawgGame(13536, 'portal', 'Portal')]),
        ])->import($this->input());

        self::assertSame(0, $result->created);
        self::assertSame(1, $result->duplicates);
        self::assertCount(1, self::getContainer()->get(GameRepository::class)->findBy(['slug' => 'portal']));
    }

    /**
     * The reason the RAWG slug is taken as-is rather than re-derived: it is what
     * lets a hand-made game be recognised instead of colliding with the unique
     * index, and the row learns which RAWG entry it is.
     */
    public function testAGameCreatedByHandIsAdoptedRatherThanDuplicated(): void
    {
        $this->existingGame('portal', 'Portal');

        $result = $this->importer([
            self::page([self::rawgGame(13536, 'portal', 'Portal')]),
        ])->import($this->input());

        self::assertSame(1, $result->duplicates);
        self::assertSame(13536, $this->game('portal')?->rawgId);
    }

    /**
     * The rule the whole service turns around. Batch 6 kept full manual editing
     * precisely so RAWG data could be corrected — an import that overwrote would
     * undo that correction on its next run.
     */
    public function testAnImportNeverOverwritesWhatIsAlreadyStored(): void
    {
        $game = $this->existingGame('portal', 'Portal — édition corrigée');
        $game->releaseYear = 2007;
        $game->imageUrl = 'https://example.test/chosen-by-hand.jpg';
        $this->entityManager->flush();

        $this->importer([
            self::page([self::rawgGame(13536, 'portal', 'Portal', image: 'https://media.rawg.io/other.jpg', released: '1999-01-01')]),
        ])->import($this->input());

        $stored = $this->game('portal');

        self::assertNotNull($stored);
        self::assertSame('Portal — édition corrigée', $stored->title);
        self::assertSame(2007, $stored->releaseYear);
        self::assertSame('https://example.test/chosen-by-hand.jpg', $stored->imageUrl);
    }

    /** Gaps, on the other hand, are exactly what an import is for. */
    public function testAKnownGameWithoutACoverGetsOne(): void
    {
        $this->existingGame('portal', 'Portal');

        $this->importer([
            self::page([self::rawgGame(13536, 'portal', 'Portal')]),
        ])->import($this->input());

        self::assertTrue($this->game('portal')?->playable, 'The missing cover is the one gap worth a download.');
    }

    /**
     * A genre seeded by hand carries no RAWG id. Creating a second "Action"
     * would violate uniq_genre_name and take the whole flush down.
     */
    public function testAGenreAlreadyNamedInTheCatalogueIsAdopted(): void
    {
        $this->entityManager->persist(new Genre('Action'));
        $this->entityManager->flush();

        $this->importer([
            self::page([self::rawgGame(1, 'a-game', 'A Game', genres: [['id' => 4, 'name' => 'Action']])]),
        ])->import($this->input());

        $genres = $this->entityManager->getRepository(Genre::class)->findBy(['name' => 'Action']);

        self::assertCount(1, $genres);
        self::assertSame(4, $genres[0]->rawgId);
    }

    /** Twenty action games in one page share one row, not twenty. */
    public function testAGenreSharedBySeveralGamesIsCreatedOnce(): void
    {
        $action = [['id' => 4, 'name' => 'Action']];
        $pc = [['id' => 4, 'name' => 'PC']];

        $this->importer([
            self::page([
                self::rawgGame(1, 'one', 'One', genres: $action, platforms: $pc),
                self::rawgGame(2, 'two', 'Two', genres: $action, platforms: $pc),
            ]),
        ])->import($this->input(limit: 2));

        self::assertCount(1, $this->entityManager->getRepository(Genre::class)->findBy(['name' => 'Action']));
        self::assertCount(1, $this->entityManager->getRepository(Platform::class)->findAll());
    }

    /** RAWG caps a page at 40, so any larger limit has to walk the pages. */
    public function testTheImportFollowsPagesUntilItHasEnough(): void
    {
        $result = $this->importer([
            self::page([self::rawgGame(1, 'one', 'One')], hasNext: true),
            self::page([self::rawgGame(2, 'two', 'Two')], hasNext: false),
        ])->import($this->input(limit: 2));

        self::assertSame(2, $result->created);
    }

    /**
     * The limit counts creations, and a known game does not eat into it.
     *
     * This is the bug the rule was written for: a catalogue holding RAWG's first
     * results filled its whole order with games it already had, reported "40
     * already known", and imported nothing — on every single run, since the
     * ordering is stable and every run restarts on page 1.
     */
    public function testAKnownGameDoesNotUseUpTheLimit(): void
    {
        $this->existingGame('one', 'One', rawgId: 1);

        $result = $this->importer([
            self::page([self::rawgGame(1, 'one', 'One')], hasNext: true),
            self::page([self::rawgGame(2, 'two', 'Two')], hasNext: false),
        ])->import($this->input(limit: 1));

        self::assertSame(1, $result->created);
        self::assertSame(1, $result->duplicates);
        self::assertNotNull($this->game('two'));
    }

    /**
     * The ceiling that pays for the rule above: an order RAWG cannot fill would
     * otherwise page on until the API runs out, hundreds of calls later.
     */
    public function testTheRunStopsAtThePageCeilingRatherThanPagingForever(): void
    {
        $this->existingGame('one', 'One', rawgId: 1);

        // Ten pages offering nothing new, and not one more: MockHttpClient throws
        // when asked for a response it was not handed, so an eleventh call fails
        // this test instead of passing unnoticed.
        $pages = array_map(
            static fn (): MockResponse => self::page([self::rawgGame(1, 'one', 'One')], hasNext: true),
            range(1, 10),
        );

        $result = $this->importer($pages)->import($this->input(limit: 5));

        self::assertSame(0, $result->created);
        self::assertSame(10, $result->examined);
    }

    /** And it stops on the limit, mid-page, rather than importing the whole page. */
    public function testTheLimitStopsTheImportInsideAPage(): void
    {
        $result = $this->importer([
            self::page([
                self::rawgGame(1, 'one', 'One'),
                self::rawgGame(2, 'two', 'Two'),
                self::rawgGame(3, 'three', 'Three'),
            ]),
        ])->import($this->input(limit: 2));

        self::assertSame(2, $result->examined);
        self::assertNull($this->game('three'));
    }

    /**
     * RAWG answers a bogus filter with 200 and an empty page. Without this
     * check, a typo would be indistinguishable from "no game matched".
     */
    public function testAnUnknownFilterFailsBeforeAnythingIsImported(): void
    {
        $importer = $this->importer([
            self::page([['id' => 4, 'slug' => 'action', 'name' => 'Action']], hasNext: false),
        ]);

        $this->expectException(UnknownRawgFilterException::class);

        $importer->import($this->input(genre: 'aventure'));
    }

    /** An aberrant year costs the year, not the game. */
    public function testAReleaseYearOutsideTheAllowedRangeIsDropped(): void
    {
        $result = $this->importer([
            self::page([self::rawgGame(1, 'pong', 'Pong', released: '1958-10-18')]),
        ])->import($this->input());

        self::assertSame(1, $result->created);
        self::assertNull($this->game('pong')?->releaseYear);
    }

    /** A title longer than the column must not take the rest of the run down. */
    public function testAnInvalidGameIsReportedWithoutBreakingTheRun(): void
    {
        $result = $this->importer([
            self::page([
                self::rawgGame(1, 'too-long', str_repeat('a', Game::TITLE_MAX_LENGTH + 1)),
                self::rawgGame(2, 'fine', 'Fine'),
            ]),
        ])->import($this->input(limit: 2));

        self::assertSame(1, $result->created);
        self::assertSame(1, $result->rejected);
        self::assertCount(1, $result->errors);
        self::assertNotNull($this->game('fine'));
    }

    // -- helpers ----------------------------------------------------------

    /** @param list<MockResponse> $responses */
    private function importer(array $responses, bool $coversAvailable = true): GameImportService
    {
        $container = self::getContainer();

        return new GameImportService(
            new RawgClient(new MockHttpClient($responses), new ArrayAdapter(), new NullLogger()),
            $this->entityManager,
            $container->get(GameRepository::class),
            new CoverDownloader(
                new MockHttpClient(static fn (): MockResponse => $coversAvailable
                    ? new MockResponse((string) base64_decode(self::PNG, true))
                    : new MockResponse('', ['http_code' => 404])),
                $this->covers,
                new NullLogger(),
            ),
            $container->get(ValidatorInterface::class),
        );
    }

    private function input(int $limit = 1, ?string $genre = null): RawgImportInput
    {
        $input = new RawgImportInput();
        $input->limit = $limit;
        $input->genre = $genre;

        return $input;
    }

    private function existingGame(string $slug, string $title, ?int $rawgId = null): Game
    {
        $game = new Game($title, $slug, $rawgId);
        $this->entityManager->persist($game);
        $this->entityManager->flush();

        return $game;
    }

    private function game(string $slug): ?Game
    {
        // Cleared first: the service wrote through this same manager, so a
        // cached instance would hide what actually reached the database.
        $this->entityManager->clear();

        $game = self::getContainer()->get(GameRepository::class)->findOneBy(['slug' => $slug]);

        if (null !== $game?->localImage) {
            $this->writtenCovers[] = $game->localImage;
        }

        return $game;
    }

    /**
     * @param list<array<string, mixed>> $results
     */
    private static function page(array $results, bool $hasNext = false): MockResponse
    {
        return new MockResponse(
            json_encode([
                'count' => \count($results),
                'next' => $hasNext ? 'https://api.rawg.io/api/games?page=2' : null,
                'results' => $results,
            ], \JSON_THROW_ON_ERROR),
            ['response_headers' => ['content-type' => 'application/json']],
        );
    }

    /**
     * One RAWG game, in the shape the API really uses — platforms wrapped, genres not.
     *
     * @param list<array{id: int, name: string}> $genres
     * @param list<array{id: int, name: string}> $platforms
     *
     * @return array<string, mixed>
     */
    private static function rawgGame(
        int $id,
        string $slug,
        string $name,
        ?string $image = 'https://media.rawg.io/media/games/cover.jpg',
        ?string $released = '2013-09-17',
        array $genres = [],
        array $platforms = [],
    ): array {
        return [
            'id' => $id,
            'slug' => $slug,
            'name' => $name,
            'released' => $released,
            'background_image' => $image,
            'genres' => $genres,
            'platforms' => array_map(static fn (array $p): array => ['platform' => $p], $platforms),
        ];
    }
}
