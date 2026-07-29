<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Fetches a cover from a remote URL and stores it locally.
 *
 * A failure is never fatal: the caller leaves Game::$localImage null and the game
 * is simply left out of the random pick.
 */
final readonly class CoverDownloader
{
    private const int TIMEOUT = 10;
    private const int MAX_BYTES = 5_000_000;

    public function __construct(
        private HttpClientInterface $httpClient,
        private CoverStorage $storage,
        private LoggerInterface $logger,
    ) {
    }

    public function download(string $url, string $filename): bool
    {
        try {
            $response = $this->httpClient->request('GET', $url, ['timeout' => self::TIMEOUT]);

            if (200 !== $response->getStatusCode()) {
                $this->logger->warning('Cover download returned {status}', ['status' => $response->getStatusCode(), 'url' => $url]);

                return false;
            }

            $contents = $this->readCapped($response, $url);
        } catch (ExceptionInterface $exception) {
            $this->logger->warning('Cover download failed: {message}', ['message' => $exception->getMessage(), 'url' => $url]);

            return false;
        }

        if (null === $contents) {
            return false;
        }

        // Guard against an error page served with a 200 status.
        if (!str_starts_with((string) (new \finfo(\FILEINFO_MIME_TYPE))->buffer($contents), 'image/')) {
            $this->logger->warning('Cover download did not return an image', ['url' => $url]);

            return false;
        }

        $this->storage->write($filename, $contents);

        return true;
    }

    /**
     * Body of the response, or null as soon as it goes past MAX_BYTES.
     *
     * Streamed rather than read through getContent(), which buffers the whole
     * body before returning: a URL announcing nothing and sending gigabytes
     * would exhaust the process before its size could ever be checked. Here the
     * chunks are counted as they arrive and the exchange is cancelled mid-flight.
     *
     * Content-Length only short-circuits the honest case — it is absent from a
     * chunked response and a lie on a hostile one, so the running total is what
     * actually enforces the limit.
     *
     * @throws ExceptionInterface
     */
    private function readCapped(ResponseInterface $response, string $url): ?string
    {
        $announced = (int) ($response->getHeaders(false)['content-length'][0] ?? 0);

        if ($announced > self::MAX_BYTES) {
            $this->logger->warning('Cover announced {bytes} bytes, over the limit', ['bytes' => $announced, 'url' => $url]);
            $response->cancel();

            return null;
        }

        $contents = '';

        foreach ($this->httpClient->stream($response) as $chunk) {
            $contents .= $chunk->getContent();

            if (\strlen($contents) > self::MAX_BYTES) {
                $this->logger->warning('Cover went over the {limit} byte limit while downloading', ['limit' => self::MAX_BYTES, 'url' => $url]);
                $response->cancel();

                return null;
            }
        }

        return $contents;
    }
}
