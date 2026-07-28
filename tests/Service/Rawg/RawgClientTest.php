<?php

declare(strict_types=1);

namespace App\Tests\Service\Rawg;

use App\Exception\RawgUnavailableException;
use App\Service\Rawg\RawgClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The client, with no network and no API key.
 *
 * MockHttpClient is the whole reason this is a plain TestCase: RawgClient is
 * handed its HTTP client, so a test can describe exactly what RAWG answers —
 * including the answers that are hard to obtain on purpose, like a 429.
 */
#[CoversClass(RawgClient::class)]
final class RawgClientTest extends TestCase
{
    /** @param list<MockResponse> $responses */
    private function client(array $responses): RawgClient
    {
        return new RawgClient(new MockHttpClient($responses), new ArrayAdapter(), new NullLogger());
    }

    private static function json(mixed $payload, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($payload, \JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    public function testItReportsWhetherAnotherPageFollows(): void
    {
        $client = $this->client([
            self::json(['count' => 2, 'next' => 'https://api.rawg.io/api/games?page=2', 'results' => [['id' => 1]]]),
            self::json(['count' => 2, 'next' => null, 'results' => [['id' => 2]]]),
        ]);

        self::assertTrue($client->searchGames(null, null, 1)['hasNextPage']);
        self::assertFalse($client->searchGames(null, null, 2)['hasNextPage']);
    }

    /**
     * The query string is the contract with RAWG, and two of its details are
     * easy to get wrong: page_size must stay at the API ceiling, and a null
     * filter must be absent rather than empty — `genres=` matches nothing.
     */
    public function testItSendsTheFiltersItWasGivenAndOmitsTheOthers(): void
    {
        $client = $this->client([
            $response = self::json(['results' => []]),
        ]);

        $client->searchGames('action', null, 3);

        $url = $response->getRequestUrl();

        self::assertStringContainsString('genres=action', $url);
        self::assertStringContainsString('page=3', $url);
        self::assertStringContainsString('page_size='.RawgClient::MAX_PAGE_SIZE, $url);
        self::assertStringNotContainsString('platforms=', $url);
    }

    public function testAnInvalidKeyIsReportedAsSuch(): void
    {
        $client = $this->client([self::json(['detail' => 'Invalid API key'], 401)]);

        $this->expectException(RawgUnavailableException::class);
        $this->expectExceptionMessageMatches('/401/');

        $client->searchGames(null, null, 1);
    }

    public function testAnExhaustedQuotaIsReportedAsSuch(): void
    {
        $client = $this->client([self::json([], 429)]);

        $this->expectException(RawgUnavailableException::class);
        $this->expectExceptionMessageMatches('/429/');

        $client->searchGames(null, null, 1);
    }

    /** A transport failure and a refusal look the same from the caller's side. */
    public function testAnUnreachableApiRaisesTheDomainException(): void
    {
        $client = $this->client([new MockResponse('', ['error' => 'Connection refused'])]);

        $this->expectException(RawgUnavailableException::class);

        $client->searchGames(null, null, 1);
    }

    /** A 200 carrying something else entirely is not a usable answer either. */
    public function testAPayloadWithoutResultsIsRefused(): void
    {
        $client = $this->client([self::json(['detail' => 'Not found'])]);

        $this->expectException(RawgUnavailableException::class);

        $client->searchGames(null, null, 1);
    }

    /**
     * /platforms holds 51 entries over pages of 50: stopping at the first page
     * would silently hide the last one.
     */
    public function testAReferenceListIsFollowedAcrossItsPages(): void
    {
        $client = $this->client([
            self::json(['next' => 'https://api.rawg.io/api/platforms?page=2', 'results' => [
                ['id' => 4, 'slug' => 'pc', 'name' => 'PC'],
            ]]),
            self::json(['next' => null, 'results' => [
                ['id' => 7, 'slug' => 'nintendo-switch', 'name' => 'Nintendo Switch'],
            ]]),
        ]);

        $platforms = $client->platforms();

        self::assertCount(2, $platforms);
        // Sorted by name, which is what the <select> shows.
        self::assertSame(['Nintendo Switch', 'PC'], array_map(static fn ($p) => $p->name, $platforms));
        self::assertSame(7, $platforms[0]->id);
    }

    /**
     * Reference lists are a fixed vocabulary; re-reading them on every render of
     * the import form would spend the free quota for nothing.
     *
     * MockHttpClient proves it: a second call with no response left would throw
     * if the cache had not answered.
     */
    public function testAReferenceListIsOnlyFetchedOnce(): void
    {
        $client = $this->client([
            self::json(['next' => null, 'results' => [['id' => 4, 'slug' => 'action', 'name' => 'Action']]]),
        ]);

        self::assertEquals($client->genres(), $client->genres());
    }

    /** Genres and platforms are cached apart, or one would answer for the other. */
    public function testGenresAndPlatformsDoNotShareACacheEntry(): void
    {
        $client = $this->client([
            self::json(['next' => null, 'results' => [['id' => 4, 'slug' => 'action', 'name' => 'Action']]]),
            self::json(['next' => null, 'results' => [['id' => 4, 'slug' => 'pc', 'name' => 'PC']]]),
        ]);

        self::assertSame('action', $client->genres()[0]->slug);
        self::assertSame('pc', $client->platforms()[0]->slug);
    }
}
