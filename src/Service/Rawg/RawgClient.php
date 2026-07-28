<?php

declare(strict_types=1);

namespace App\Service\Rawg;

use App\Dto\RawgReference;
use App\Exception\RawgUnavailableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Everything this project knows about talking to RAWG, and nothing else.
 *
 * It speaks HTTP and returns plain arrays; it never touches Doctrine and never
 * decides what to do with a game. GameImportService does that. The split is what
 * lets the import be tested against a MockHttpClient with no database, and the
 * mapping be tested with no network.
 *
 * The API key appears nowhere below: the `rawg.client` scoped client declared in
 * framework.yaml carries the base URI and the `key` query parameter. Naming the
 * constructor argument $rawgClient is what binds this class to that client —
 * Symfony matches a scoped client to an argument named after it, so the wiring
 * is the parameter name itself.
 */
final readonly class RawgClient
{
    /**
     * RAWG caps page_size at 40. Asking for 100 answers 200 with 40 results and
     * no warning, so the ceiling has to be known here rather than discovered.
     */
    public const int MAX_PAGE_SIZE = 40;

    /**
     * Most-added first. A guessing game needs games players might recognise, and
     * `added` (how many RAWG users put the game in a collection) is the closest
     * thing the API offers to notoriety. Not an admin-facing option: importing
     * obscure games is never the goal.
     */
    private const string ORDERING = '-added';

    /**
     * Genres and platforms are a fixed vocabulary — 19 and 51 entries that have
     * not moved in years. A week of cache costs nothing and spares the quota on
     * every render of the import form.
     */
    private const int REFERENCE_TTL = 604800;

    /** Safety net on the reference pagination, so a broken `next` cannot spin. */
    private const int REFERENCE_MAX_PAGES = 5;

    public function __construct(
        private HttpClientInterface $rawgClient,
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * One page of games, filters applied.
     *
     * The page size is always MAX_PAGE_SIZE: RAWG paginates by offset, so
     * shrinking the last page to fit a --limit would shift every following
     * offset. The caller trims what it does not need.
     *
     * @return array{results: list<array<string, mixed>>, hasNextPage: bool}
     */
    public function searchGames(?string $genre, ?int $platformId, int $page): array
    {
        $payload = $this->get('games', array_filter([
            'ordering' => self::ORDERING,
            'page_size' => self::MAX_PAGE_SIZE,
            'page' => $page,
            // Left out entirely when null: an empty `genres=` would be read as a
            // filter matching nothing rather than as no filter at all.
            'genres' => $genre,
            'platforms' => $platformId,
        ], static fn (mixed $value): bool => null !== $value));

        /** @var list<array<string, mixed>> $results */
        $results = array_values(array_filter(
            \is_array($payload['results'] ?? null) ? $payload['results'] : [],
            \is_array(...),
        ));

        return [
            'results' => $results,
            // RAWG hands back the URL of the next page, or null on the last one.
            'hasNextPage' => null !== ($payload['next'] ?? null),
        ];
    }

    /** @return list<RawgReference> */
    public function genres(): array
    {
        return $this->references('genres');
    }

    /** @return list<RawgReference> */
    public function platforms(): array
    {
        return $this->references('platforms');
    }

    /**
     * A whole reference list, paginated then cached.
     *
     * /platforms holds 51 entries over pages of 50, so even a "small" list has
     * to be followed to its end — the kind of detail that would have silently
     * hidden the last platform.
     *
     * @return list<RawgReference>
     */
    private function references(string $endpoint): array
    {
        /** @var list<RawgReference> $references */
        $references = $this->cache->get(
            'rawg.reference.'.$endpoint,
            function (ItemInterface $item) use ($endpoint): array {
                $item->expiresAfter(self::REFERENCE_TTL);

                $references = [];
                $page = 1;

                do {
                    $payload = $this->get($endpoint, ['page' => $page, 'page_size' => 50]);
                    $rows = \is_array($payload['results'] ?? null) ? $payload['results'] : [];

                    foreach ($rows as $row) {
                        if (!\is_array($row) || !isset($row['id'], $row['slug'], $row['name'])) {
                            continue;
                        }

                        $references[] = new RawgReference((int) $row['id'], (string) $row['slug'], (string) $row['name']);
                    }

                    ++$page;
                } while (null !== ($payload['next'] ?? null) && $page <= self::REFERENCE_MAX_PAGES);

                usort($references, static fn (RawgReference $a, RawgReference $b): int => $a->name <=> $b->name);

                return $references;
            },
        );

        return $references;
    }

    /**
     * The one place where an HTTP exchange is turned into either an array or a
     * domain exception.
     *
     * toArray(false) is deliberate: without it, a 401 would surface as a
     * ClientException whose message quotes the URL — API key included — into the
     * logs. Reading the status first keeps the secret out of everything this
     * method can produce.
     *
     * @param array<string, scalar> $query
     *
     * @return array<string, mixed>
     */
    private function get(string $endpoint, array $query): array
    {
        try {
            $response = $this->rawgClient->request('GET', $endpoint, ['query' => $query]);
            $status = $response->getStatusCode();

            if (Response::HTTP_OK !== $status) {
                $this->logger->error('RAWG answered {status} on {endpoint}', ['status' => $status, 'endpoint' => $endpoint]);

                throw match ($status) {
                    Response::HTTP_UNAUTHORIZED => RawgUnavailableException::invalidKey(),
                    Response::HTTP_TOO_MANY_REQUESTS => RawgUnavailableException::quotaExceeded(),
                    default => RawgUnavailableException::unexpectedStatus($status),
                };
            }

            $payload = $response->toArray(false);
        } catch (ExceptionInterface $exception) {
            // Timeout, DNS failure, connection reset, unparsable JSON: from here
            // they are one and the same event.
            $this->logger->error('RAWG request failed: {message}', ['message' => $exception->getMessage(), 'endpoint' => $endpoint]);

            throw RawgUnavailableException::transport($exception);
        }

        if (!isset($payload['results'])) {
            throw RawgUnavailableException::malformedPayload();
        }

        return $payload;
    }
}
