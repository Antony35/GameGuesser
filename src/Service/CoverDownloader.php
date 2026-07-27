<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches a cover from a remote URL and stores it locally.
 *
 * A failure is never fatal: the caller leaves Game::$localImage null and the game
 * is simply left out of the random pick.
 */
final class CoverDownloader
{
    private const int TIMEOUT = 10;
    private const int MAX_BYTES = 5_000_000;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CoverStorage $storage,
        private readonly LoggerInterface $logger,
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

            $contents = $response->getContent();
        } catch (ExceptionInterface $exception) {
            $this->logger->warning('Cover download failed: {message}', ['message' => $exception->getMessage(), 'url' => $url]);

            return false;
        }

        // Guard against an error page served with a 200 status.
        if (\strlen($contents) > self::MAX_BYTES || !str_starts_with((string) (new \finfo(\FILEINFO_MIME_TYPE))->buffer($contents), 'image/')) {
            $this->logger->warning('Cover download did not return an image', ['url' => $url]);

            return false;
        }

        $this->storage->write($filename, $contents);

        return true;
    }
}
