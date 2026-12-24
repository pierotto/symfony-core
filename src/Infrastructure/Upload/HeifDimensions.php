<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

/**
 * HEIC and AVIF are boxes of ISO/IEC 14496-12: a length, a four-letter type and a content that may be more boxes.
 * ISO/IEC 23008-12 puts the dimensions of every image in the file into meta > iprp > ipco > ispe.
 * Works with bytes, so the string functions are native.
 *
 * @internal
 */
final class HeifDimensions
{
    private const int MAX_TOP_LEVEL_BOXES = 1000;
    private const int MAX_METADATA_BYTES = 4 * 1024 ** 2;

    /**
     * The file holds the photo, its tiles and previews. The largest one is what decoding may cost.
     *
     * @return array{int, int}|null
     */
    public static function read(string $path): ?array
    {
        $largest = null;
        foreach (self::metadata($path) as $metadata) {
            foreach (self::children($metadata, 'iprp') as $properties) {
                foreach (self::children($properties, 'ipco') as $container) {
                    foreach (self::children($container, 'ispe') as $extent) {
                        $dimensions = self::dimensions($extent);
                        if (null !== $dimensions && (null === $largest || $dimensions[0] * $dimensions[1] > $largest[0] * $largest[1])) {
                            $largest = $dimensions;
                        }
                    }
                }
            }
        }

        return $largest;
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
    private static function dimensions(string $extent): ?array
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
