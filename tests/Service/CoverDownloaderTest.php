<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\CoverDownloader;
use App\Service\CoverStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What the downloader has to refuse.
 *
 * The size limit is the one worth a test of its own: it guards the process
 * against a URL that answers 200 and never stops sending.
 */
#[CoversClass(CoverDownloader::class)]
final class CoverDownloaderTest extends TestCase
{
    /** A 1x1 transparent PNG, so finfo really sees an image. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private string $directory;
    private CoverStorage $storage;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/gameguesser-covers-'.bin2hex(random_bytes(4));
        $this->storage = new CoverStorage($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testAnImageIsStoredUnderTheGivenName(): void
    {
        $downloader = $this->downloader(new MockResponse((string) base64_decode(self::PNG, true)));

        self::assertTrue($downloader->download('https://example.test/cover.png', 'hades.png'));
        self::assertTrue($this->storage->exists('hades.png'));
    }

    /**
     * An honest server announces its size, and the exchange stops before a byte
     * of body is read.
     */
    public function testAnOversizedContentLengthIsRefusedBeforeReadingTheBody(): void
    {
        $downloader = $this->downloader(new MockResponse('', [
            'response_headers' => ['content-length' => '6000000'],
        ]));

        self::assertFalse($downloader->download('https://example.test/huge.png', 'huge.png'));
        self::assertFalse($this->storage->exists('huge.png'));
    }

    /**
     * The case the fix exists for: no announced length, and a body past the
     * limit. getContent() used to buffer all of it before anyone could look.
     */
    public function testABodyGrowingPastTheLimitIsDroppedMidFlight(): void
    {
        $downloader = $this->downloader(new MockResponse(str_repeat('x', 6_000_000)));

        self::assertFalse($downloader->download('https://example.test/huge.png', 'huge.png'));
        self::assertFalse($this->storage->exists('huge.png'));
    }

    /** An HTML error page served with a 200 is not a cover. */
    public function testAnythingThatIsNotAnImageIsRefused(): void
    {
        $downloader = $this->downloader(new MockResponse('<html>Not found</html>'));

        self::assertFalse($downloader->download('https://example.test/oops', 'oops.jpg'));
        self::assertFalse($this->storage->exists('oops.jpg'));
    }

    private function downloader(MockResponse $response): CoverDownloader
    {
        return new CoverDownloader(new MockHttpClient($response), $this->storage, new NullLogger());
    }
}
