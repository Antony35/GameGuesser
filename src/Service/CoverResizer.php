<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Shrinks a cover wider than MAX_WIDTH before it is stored.
 *
 * RAWG serves backgrounds up to 4K, around 1 MB each: kept as they are, forty
 * covers alone would fill the disk of a small host. At MAX_WIDTH one weighs about
 * 80 KB, so two hundred fit in 16 MB, and a 16:9 cover is still 576 px tall for a
 * reveal grid that never exceeds 620.
 *
 * The output keeps the input's format, because the stored filename already
 * carries its extension. Anything this class cannot decode or re-encode is
 * returned untouched: a cover too big is better than no cover.
 */
final readonly class CoverResizer
{
    public const int MAX_WIDTH = 1024;
    private const int JPEG_QUALITY = 78;
    private const int WEBP_QUALITY = 80;
    private const int PNG_COMPRESSION = 9;

    public function shrink(string $contents): string
    {
        $info = @getimagesizefromstring($contents);

        if (false === $info || $info[0] <= self::MAX_WIDTH) {
            return $contents;
        }

        $image = @imagecreatefromstring($contents);

        if (false === $image) {
            return $contents;
        }

        $resized = imagescale($image, self::MAX_WIDTH);

        if (false === $resized) {
            return $contents;
        }

        if (\IMAGETYPE_PNG === $info[2] || \IMAGETYPE_WEBP === $info[2]) {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
        }

        ob_start();
        $written = match ($info[2]) {
            \IMAGETYPE_JPEG => imagejpeg($resized, null, self::JPEG_QUALITY),
            \IMAGETYPE_PNG => imagepng($resized, null, self::PNG_COMPRESSION),
            \IMAGETYPE_WEBP => imagewebp($resized, null, self::WEBP_QUALITY),
            default => false,
        };
        $output = (string) ob_get_clean();

        return $written && '' !== $output ? $output : $contents;
    }
}
