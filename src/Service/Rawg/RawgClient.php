<?php

declare(strict_types=1);

namespace App\Service\Rawg;

use App\Dto\RawgReference;
use App\Exception\RawgUnavailableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Everything this project knows about talking to RAWG, and nothing else: it
 * speaks HTTP and returns plain arrays, GameImportService decides what to do
 * with them.
 *
 * The API key appears nowhere below — the `rawg.client` scoped client of
 * framework.yaml carries it. #[Target] names that client explicitly: a typo
 * there fails at container build instead of handing over the generic client.
 */
final readonly class RawgClient
{
    /** RAWG caps page_size at 40, and answers a bigger ask with 40 and no warning. */
    public const int MAX_PAGE_SIZE = 40;

    /**
     * Most-added first: a guessing game needs games players might recognise, and
     * `added` is the closest thing the API offers to notoriety. Not an option —
     * importing obscure games is never the goal.
     */
    private const string ORDERING = '-added';

    /** A fixed vocabulary: a week of cache spares the quota on every form render. */
    private const int REFERENCE_TTL = 604800;

    /** Safety net on the reference pagination, so a broken `next` cannot spin. */
    private const int REFERENCE_MAX_PAGES = 5;

    public function __construct(
        #[Target('rawg.client')]
        private HttpClientInterface $rawgClient,
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The page size is always MAX_PAGE_SIZE: RAWG paginates by offset, so
     * shrinking the last page to fit a --limit would shift every following one.
     * The caller trims what it does not need.
     *
     * @return array{results: list<array<string, mixed>>, hasNextPage: bool}
     */
    public function searchGames(?string $genre, ?int $platformId, int $page): array
    {
        $payload = $this->get('games', array_filter([
            'ordering' => self::ORDERING,
            'page_size' => self::MAX_PAGE_SIZE,
            'page' => $page,
            // Dropped when null: an empty `genres=` reads as a filter matching
            // nothing rather than as no filter at all.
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
     * /platforms holds 51 entries over pages of 50, so even a "small" list has to
     * be followed to its end or the last platform silently disappears.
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
     * toArray(false) is deliberate: left to true, a 401 surfaces as a
     * ClientException whose message quotes the URL — API key included — into the
     * logs. Reading the status first keeps the secret out of anything this method
     * can produce.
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
            // Timeout, DNS failure, reset, unparsable JSON: one event from here.
            $this->logger->error('RAWG request failed: {message}', ['message' => $exception->getMessage(), 'endpoint' => $endpoint]);

            throw RawgUnavailableException::transport($exception);
        }

        if (!isset($payload['results'])) {
            throw RawgUnavailableException::malformedPayload();
        }

        return $payload;
    }
}
