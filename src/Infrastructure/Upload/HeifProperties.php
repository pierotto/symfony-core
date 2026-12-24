<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

/**
 * HEIC and AVIF are boxes of ISO/IEC 14496-12: a length, a four-letter type and a content that may be more boxes.
 * ISO/IEC 23008-12 puts the properties of every image in the file into meta > iprp > ipco.
 * Works with bytes, so the string functions are native.
 *
 * @internal
 */
final class HeifProperties
{
    private const int MAX_TOP_LEVEL_BOXES = 1000;
    private const int MAX_METADATA_BYTES = 4 * 1024 ** 2;

    /**
     * The file holds the photo, its tiles and previews. The largest one is what decoding may cost.
     *
     * @return array{int, int}|null
     */
    public static function dimensions(string $path): ?array
    {
        $largest = null;
        foreach (self::properties($path, 'ispe') as $extent) {
            $dimensions = self::extent($extent);
            if (null !== $dimensions && (null === $largest || $dimensions[0] * $dimensions[1] > $largest[0] * $largest[1])) {
                $largest = $dimensions;
            }
        }

        return $largest;
    }

    /**
     * Of all the images in the file, a narrow photo has a smaller area than its tile.
     */
    public static function longestSide(string $path): int
    {
        $longest = 0;
        foreach (self::properties($path, 'ispe') as $extent) {
            $longest = \max($longest, ...self::extent($extent) ?? [0]);
        }

        return $longest;
    }

    /**
     * The visible part of an image whose data are padded to whole blocks, before the rotation.
     *
     * @return array{int, int}|null null when nothing is cut off
     */
    public static function croppedDimensions(string $path): ?array
    {
        foreach (self::properties($path, 'clap') as $crop) {
            if (\strlen($crop) >= 16 && self::integer($crop, 4) > 0 && self::integer($crop, 12) > 0) {
                return [
                    \max(1, \intdiv(self::integer($crop, 0), self::integer($crop, 4))),
                    \max(1, \intdiv(self::integer($crop, 8), self::integer($crop, 12))),
                ];
            }
        }

        return null;
    }

    /**
     * The rotation and the mirroring, which replace the orientation in EXIF.
     *
     * @return int the same transformation as a value of EXIF
     */
    public static function orientation(string $path): int
    {
        $turns = $mirror = null;
        foreach (self::properties($path, 'irot') as $rotation) {
            $turns ??= \ord($rotation) & 3;
        }
        foreach (self::properties($path, 'imir') as $mirroring) {
            $mirror ??= \ord($mirroring) & 1;
        }

        // Quarter turns are counter-clockwise and come first. A mirror of 0 swaps the top and the bottom, 1 the sides.
        $orientations = match ($mirror) {
            null => [1, 8, 3, 6],
            0 => [4, 5, 2, 7],
            1 => [2, 7, 4, 5],
        };

        return $orientations[$turns ?? 0];
    }

    public static function colorProfile(string $path): ?string
    {
        foreach (self::properties($path, 'colr') as $color) {
            if (\in_array(\substr($color, 0, 4), ['prof', 'rICC'], true)) {
                return \substr($color, 4);
            }
        }

        return null;
    }

    /**
     * @return iterable<string>
     */
    private static function properties(string $path, string $type): iterable
    {
        foreach (self::metadata($path) as $metadata) {
            foreach (self::children($metadata, 'iprp') as $properties) {
                foreach (self::children($properties, 'ipco') as $container) {
                    yield from self::children($container, $type);
                }
            }
        }
    }

    /**
     * @return iterable<string>
     */
    private static function metadata(string $path): iterable
    {
        // Filesystem::readFile() would load the whole photo because of its header.
        $file = @\fopen($path, 'r');
        if (false === $file) {
            return;
        }

        $offset = 0;
        for ($count = 0; $count < self::MAX_TOP_LEVEL_BOXES && 0 === \fseek($file, $offset); ++$count) {
            $box = self::header((string) \fread($file, 16), \PHP_INT_MAX);
            if (null === $box) {
                return;
            }

            [$type, $headerLength, $length] = $box;
            if ('meta' === $type && $length <= self::MAX_METADATA_BYTES) {
                \fseek($file, $offset + $headerLength);
                // Four bytes of version and flags come before the boxes.
                yield \substr((string) \stream_get_contents($file, $length - $headerLength), 4);
            }

            if ($length > \PHP_INT_MAX - $offset) {
                return;
            }
            $offset += $length;
        }
    }

    /**
     * @return iterable<string>
     */
    private static function children(string $content, string $wantedType): iterable
    {
        $offset = 0;
        while (null !== $box = self::header(\substr($content, $offset, 16), \strlen($content) - $offset)) {
            [$type, $headerLength, $length] = $box;
            if ($wantedType === $type) {
                yield \substr($content, $offset + $headerLength, $length - $headerLength);
            }
            $offset += $length;
        }
    }

    /**
     * @return array{string, int, int}|null type, length of the header and of the whole box
     */
    private static function header(string $bytes, int $available): ?array
    {
        if (\strlen($bytes) < 8) {
            return null;
        }

        $headerLength = 8;
        $length = self::integer($bytes, 0);
        if (1 === $length && 16 === \strlen($bytes)) {
            $headerLength = 16;
            $length = self::integer($bytes, 8) << 32 | self::integer($bytes, 12);
        } elseif (0 === $length) {
            $length = $available;
        }

        return $length < $headerLength || $length > $available ? null : [\substr($bytes, 4, 4), $headerLength, $length];
    }

    /**
     * @return array{int, int}|null
     */
    private static function extent(string $extent): ?array
    {
        if (\strlen($extent) < 12) {
            return null;
        }

        $width = self::integer($extent, 4);
        $height = self::integer($extent, 8);

        return $width > 0 && $height > 0 ? [$width, $height] : null;
    }

    private static function integer(string $bytes, int $offset): int
    {
        return \ord($bytes[$offset]) << 24 | \ord($bytes[$offset + 1]) << 16 | \ord($bytes[$offset + 2]) << 8 | \ord($bytes[$offset + 3]);
    }
}
