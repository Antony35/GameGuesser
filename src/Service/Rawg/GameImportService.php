<?php

declare(strict_types=1);

namespace App\Service\Rawg;

use App\Dto\ImportResult;
use App\Dto\RawgImportInput;
use App\Dto\RawgReference;
use App\Entity\Game;
use App\Entity\Genre;
use App\Entity\Platform;
use App\Exception\UnknownRawgFilterException;
use App\Repository\GameRepository;
use App\Service\CoverDownloader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Turns RAWG results into rows of this project's catalogue, for the console
 * command and the admin form alike.
 *
 * The rule that governs everything here: **an import never overwrites what is
 * already stored, it only fills gaps.** RAWG produces data worth correcting by
 * hand, and overwriting would undo those corrections on the next run.
 *
 * Not readonly, unlike the pure services: it holds a per-run lookup cache.
 */
final class GameImportService
{
    /** Extensions a cover file may carry, anything else falls back to jpg. */
    private const array COVER_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * How many RAWG pages one run may walk. Since a known game no longer counts
     * against the limit, an order for twenty games the API cannot supply would
     * page on until RAWG runs out — hundreds of calls.
     */
    private const int MAX_PAGES = 10;

    /** @var array<class-string, array<int, Genre|Platform>> Keyed by class then RAWG id, reset on every run. */
    private array $referenceCache = [];

    /** @var array<string, true> Slugs handled during this run. */
    private array $seenSlugs = [];

    public function __construct(
        private readonly RawgClient $client,
        private readonly EntityManagerInterface $entityManager,
        private readonly GameRepository $games,
        private readonly CoverDownloader $covers,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * Imports up to $input->limit games RAWG holds and this catalogue does not.
     *
     * The limit counts creations, not results walked past: a catalogue already
     * holding RAWG's first page would otherwise fill its whole order with games
     * it has, and import nothing, forever.
     *
     * $onProgress is a callable and not a dispatched event: the only subscriber
     * this will ever have is a ProgressBar, and a callback keeps the Console
     * component out of a service the web also calls. It fires on a creation, so
     * a caller can size a bar on the limit.
     *
     * @param callable(string): void|null $onProgress
     *
     * @throws \App\Exception\RawgUnavailableException RAWG could not be reached
     * @throws UnknownRawgFilterException              a filter names something RAWG does not know
     */
    public function import(RawgImportInput $input, ?callable $onProgress = null): ImportResult
    {
        $this->referenceCache = [];
        $this->seenSlugs = [];

        // Before the first search: an unknown filter must fail loudly rather than
        // come back as an empty page. The lists are first-class callables and not
        // arrays because an argument is evaluated whether the callee uses it or
        // not — $this->client->genres() would cost two API calls on every
        // unfiltered import, the common case.
        $genre = $this->resolveFilter($input->genre, 'Genre', $this->client->genres(...))?->slug;
        $platformId = $this->resolveFilter($input->platform, 'Plateforme', $this->client->platforms(...))?->id;

        $result = new ImportResult();

        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $payload = $this->client->searchGames($genre, $platformId, $page);

            foreach ($payload['results'] as $row) {
                $before = $result->created;
                $this->importOne($row, $result);

                if (null !== $onProgress && $result->created > $before) {
                    $onProgress(\is_string($row['name'] ?? null) ? $row['name'] : '');
                }

                if ($result->created >= $input->limit) {
                    break 2;
                }
            }

            if (!$payload['hasNextPage'] || [] === $payload['results']) {
                break;
            }
        }

        // One flush for the run: every game was validated before being persisted,
        // so none can take the others down with it.
        $this->entityManager->flush();

        return $result;
    }

    /**
     * @param callable(): list<RawgReference> $referenceList
     *
     * @throws UnknownRawgFilterException
     */
    private function resolveFilter(?string $slug, string $kind, callable $referenceList): ?RawgReference
    {
        if (null === $slug || '' === $slug) {
            return null;
        }

        $references = $referenceList();
        $match = array_find($references, static fn (RawgReference $reference): bool => $reference->slug === $slug);

        if (null === $match) {
            throw new UnknownRawgFilterException($kind, $slug, array_map(static fn (RawgReference $reference): string => $reference->slug, $references));
        }

        return $match;
    }

    /** @param array<string, mixed> $row */
    private function importOne(array $row, ImportResult $result): void
    {
        $rawgId = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null;
        $slug = \is_string($row['slug'] ?? null) ? $row['slug'] : null;
        $title = trim(\is_string($row['name'] ?? null) ? $row['name'] : '');

        if (null === $rawgId || null === $slug || '' === $title) {
            $result->recordRejected('Un résultat RAWG sans identifiant, slug ou titre a été ignoré.');

            return;
        }

        // RAWG repeats a game across two pages when its ranking shifts mid-import,
        // and findOneBy cannot catch it: the first copy is persisted but not
        // flushed, so no query sees it.
        if (isset($this->seenSlugs[$slug])) {
            $result->recordDuplicate();

            return;
        }

        $this->seenSlugs[$slug] = true;

        $imageUrl = \is_string($row['background_image'] ?? null) ? $row['background_image'] : null;

        // The slug branch is what recognises a game created by hand instead of
        // duplicating it, and the reason the RAWG slug is taken as-is.
        $existing = $this->games->findOneBy(['rawgId' => $rawgId]) ?? $this->games->findOneBy(['slug' => $slug]);

        if (null !== $existing) {
            $this->fillGaps($existing, $row, $rawgId, $imageUrl);
            $result->recordDuplicate();

            return;
        }

        if (null === $imageUrl) {
            // No reason: the ordinary case, and forty identical lines would bury
            // the ones worth reading.
            $result->recordRejected();

            return;
        }

        $game = new Game($title, $slug, $rawgId);
        $game->imageUrl = $imageUrl;
        $game->releaseYear = $this->releaseYear($row);

        // Before anything is downloaded or persisted: one title longer than the
        // column would blow up the final flush and lose the whole run.
        $violations = $this->validator->validate($game);

        if (0 !== \count($violations)) {
            $result->recordRejected(\sprintf('« %s » refusé : %s', $title, $violations->get(0)->getMessage()));

            return;
        }

        if (!$this->downloadCover($game)) {
            $result->recordRejected();

            return;
        }

        $this->attachGenres($game, $row);
        $this->attachPlatforms($game, $row);

        $this->entityManager->persist($game);
        $result->recordCreated();
    }

    /**
     * Completes a game already in the catalogue, never contradicting it: ??= is
     * the whole policy in one operator.
     *
     * @param array<string, mixed> $row
     */
    private function fillGaps(Game $game, array $row, int $rawgId, ?string $imageUrl): void
    {
        // Adoption: a game typed into the panel learns which RAWG entry it is, so
        // the next run matches on the id rather than on the slug.
        $game->rawgId ??= $rawgId;
        $game->releaseYear ??= $this->releaseYear($row);
        $game->imageUrl ??= $imageUrl;

        // The one gap worth a network call: it is the only one that makes a game
        // unplayable.
        if (!$game->playable && null !== $game->imageUrl) {
            $this->downloadCover($game);
        }

        // Only when empty: adding to a filled collection would bring back a genre
        // an admin deliberately removed, on every import.
        if ($game->genres->isEmpty()) {
            $this->attachGenres($game, $row);
        }

        if ($game->platforms->isEmpty()) {
            $this->attachPlatforms($game, $row);
        }
    }

    private function downloadCover(Game $game): bool
    {
        $url = $game->imageUrl;

        if (null === $url) {
            return false;
        }

        // Named after the slug, like every other cover in this project, so
        // GameCoverManager can replace it later without knowing where it came
        // from. The extension follows the URL because RAWG serves png too.
        $filename = $game->slug.'.'.$this->extensionOf($url);

        if (!$this->covers->download($url, $filename)) {
            return false;
        }

        $game->localImage = $filename;

        return true;
    }

    private function extensionOf(string $url): string
    {
        $extension = strtolower(pathinfo((string) parse_url($url, \PHP_URL_PATH), \PATHINFO_EXTENSION));

        return \in_array($extension, self::COVER_EXTENSIONS, true) ? $extension : 'jpg';
    }

    /**
     * An aberrant year drops to null instead of costing the game its import: it
     * only decorates the end-of-round recap.
     *
     * @param array<string, mixed> $row
     */
    private function releaseYear(array $row): ?int
    {
        $released = $row['released'] ?? null;

        if (!\is_string($released) || 1 !== preg_match('/^(\d{4})/', $released, $matches)) {
            return null;
        }

        $year = (int) $matches[1];

        return $year >= Game::RELEASE_YEAR_MIN && $year <= Game::RELEASE_YEAR_MAX ? $year : null;
    }

    /** @param array<string, mixed> $row */
    private function attachGenres(Game $game, array $row): void
    {
        foreach ($this->referencesIn($row, 'genres') as [$rawgId, $name]) {
            $game->addGenre($this->findOrCreate(Genre::class, $rawgId, $name));
        }
    }

    /** @param array<string, mixed> $row */
    private function attachPlatforms(Game $game, array $row): void
    {
        foreach ($this->referencesIn($row, 'platforms') as [$rawgId, $name]) {
            $game->addPlatform($this->findOrCreate(Platform::class, $rawgId, $name));
        }
    }

    /**
     * A Genre or a Platform, from cache, from the database, or brand new.
     *
     * By RAWG id first, then by name — the name branch recognises a reference
     * created by hand, whose duplicate would violate uniq_genre_name.
     *
     * The per-run cache stops twenty action games from each creating their own
     * "Action": the first is persisted but not flushed, so no query sees it.
     *
     * @template T of Genre|Platform
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function findOrCreate(string $class, int $rawgId, string $name): Genre|Platform
    {
        if (isset($this->referenceCache[$class][$rawgId])) {
            /** @var T $cached */
            $cached = $this->referenceCache[$class][$rawgId];

            return $cached;
        }

        $repository = $this->entityManager->getRepository($class);
        $reference = $repository->findOneBy(['rawgId' => $rawgId]) ?? $repository->findOneBy(['name' => $name]);

        if (null === $reference) {
            $reference = new $class($name, $rawgId);
            $this->entityManager->persist($reference);
        } else {
            $reference->rawgId ??= $rawgId;
        }

        $this->referenceCache[$class][$rawgId] = $reference;

        return $reference;
    }

    /**
     * Flattens the two reference shapes RAWG uses into (id, name) pairs.
     *
     * `genres` holds the objects directly, `platforms` wraps each one in a
     * `{platform: {...}}` envelope — reading `$row['platforms'][0]['name']`
     * would quietly yield nothing.
     *
     * @param array<string, mixed> $row
     *
     * @return list<array{int, string}>
     */
    private function referencesIn(array $row, string $key): array
    {
        $rows = \is_array($row[$key] ?? null) ? $row[$key] : [];
        $pairs = [];

        foreach ($rows as $entry) {
            if (!\is_array($entry)) {
                continue;
            }

            $reference = 'platforms' === $key ? ($entry['platform'] ?? null) : $entry;

            if (!\is_array($reference) || !isset($reference['id'], $reference['name']) || !is_numeric($reference['id'])) {
                continue;
            }

            $name = trim((string) $reference['name']);

            if ('' !== $name) {
                $pairs[] = [(int) $reference['id'], $name];
            }
        }

        return $pairs;
    }
}
