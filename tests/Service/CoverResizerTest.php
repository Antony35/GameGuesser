<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\CoverResizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A cover wider than the limit comes out narrower and in the same format;
 * everything else comes out byte for byte as it went in.
 */
#[CoversClass(CoverResizer::class)]
final class CoverResizerTest extends TestCase
{
    public function testAWideJpegIsScaledDownToTheMaximumWidth(): void
    {
        $output = (new CoverResizer())->shrink($this->image(3840, 2160, 'jpeg'));

        $info = getimagesizefromstring($output);
        self::assertNotFalse($info);
        self::assertSame(CoverResizer::MAX_WIDTH, $info[0]);
        self::assertSame(720, $info[1], 'the aspect ratio is kept');
        self::assertSame(\IMAGETYPE_JPEG, $info[2]);
    }

    public function testAWidePngStaysAPng(): void
    {
        $output = (new CoverResizer())->shrink($this->image(2000, 1000, 'png'));

        $info = getimagesizefromstring($output);
        self::assertNotFalse($info);
        self::assertSame(CoverResizer::MAX_WIDTH, $info[0]);
        self::assertSame(\IMAGETYPE_PNG, $info[2]);
    }

    public function testANarrowCoverIsLeftUntouched(): void
    {
        $input = $this->image(800, 450, 'jpeg');

        self::assertSame($input, (new CoverResizer())->shrink($input));
    }

    public function testSomethingThatIsNotAnImageIsLeftUntouched(): void
    {
        self::assertSame('not an image', (new CoverResizer())->shrink('not an image'));
    }

    private function image(int $width, int $height, string $format): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);

        ob_start();
        'png' === $format ? imagepng($image) : imagejpeg($image);

        return (string) ob_get_clean();
    }
}
