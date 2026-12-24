<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

/**
 * Reads the dimensions from the header, without decoding the image.
 *
 * @internal
 */
final class ImageDimensions
{
    /**
     * @return array{int, int}|null width and height in pixels
     */
    public static function read(string $path, string $mimeType): ?array
    {
        // getimagesize() gives up on images composed of more than 16 tiles, which photos from phones are.
        if (\str_starts_with($mimeType, 'image/hei') || \str_starts_with($mimeType, 'image/avif')) {
            return HeifDimensions::read($path);
        }

        /** @var array<int|string, int|string>|false $size */
        $size = @\getimagesize($path);
        if (false === $size) {
            return null;
        }

        // An SVG may be measured in millimetres, which says nothing about pixels.
        $isInPixels = 'px' === ($size['width_unit'] ?? 'px') && 'px' === ($size['height_unit'] ?? 'px');
        $width = $size[0] ?? null;
        $height = $size[1] ?? null;

        return $isInPixels && \is_int($width) && \is_int($height) && $width > 0 && $height > 0 ? [$width, $height] : null;
    }
}
