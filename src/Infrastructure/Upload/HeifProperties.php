<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Utils\Numbers;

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
     * What a viewer shows: the primary image of the file with its crop and rotation, in the order the file gives them.
     *
     * @return array{int, int}|null null when the file does not say which image it is
     */
    public static function displayedDimensions(string $path): ?array
    {
        $dimensions = null;
        foreach (self::primaryProperties($path) as [$type, $content]) {
            $dimensions = match ($type) {
                'ispe' => $dimensions ?? self::extent($content),
                'clap' => null === $dimensions ? null : self::cropped($dimensions, $content),
                'irot' => null !== $dimensions && 1 === ((self::number($content, 0, 1) ?? 0) & 1) ? [$dimensions[1], $dimensions[0]] : $dimensions,
                default => $dimensions,
            };
        }

        return $dimensions;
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
            $turns ??= (self::number($rotation, 0, 1) ?? 0) & 3;
        }
        foreach (self::properties($path, 'imir') as $mirroring) {
            $mirror ??= (self::number($mirroring, 0, 1) ?? 0) & 1;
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
     * "pitm" holds the number of the primary image, "ipma" the positions of the properties of each image in "ipco".
     *
     * @return list<array{string, string}> type and content
     */
    private static function primaryProperties(string $path): array
    {
        foreach (self::metadata($path) as $metadata) {
            $primary = \array_first([...self::children($metadata, 'pitm')]);
            $item = null === $primary ? null : self::number($primary, 4, self::version($primary) > 0 ? 4 : 2);
            if (null === $item) {
                continue;
            }

            foreach (self::children($metadata, 'iprp') as $properties) {
                $container = \array_first([...self::children($properties, 'ipco')]);
                $boxes = null === $container ? [] : [...self::boxes($container)];
                foreach (self::children($properties, 'ipma') as $associations) {
                    $positions = self::associatedPositions($associations, $item);
                    if ([] !== $positions) {
                        return \array_values(\array_filter(\array_map(static fn (int $position): ?array => $boxes[$position - 1] ?? null, $positions)));
                    }
                }
            }
        }

        return [];
    }

    /**
     * @return list<int> counted from one
     */
    private static function associatedPositions(string $associations, int $wantedItem): array
    {
        $itemLength = self::version($associations) > 0 ? 4 : 2;
        // The highest bit only says whether the property is essential.
        $isLong = 1 === ((self::number($associations, 3, 1) ?? 0) & 1);
        $length = $isLong ? 2 : 1;
        $mask = $isLong ? 0x7FFF : 0x7F;
        $offset = 8;

        for ($entry = self::number($associations, 4, 4) ?? 0; $entry > 0; --$entry) {
            $item = self::number($associations, $offset, $itemLength);
            $count = self::number($associations, $offset + $itemLength, 1);
            if (null === $item || null === $count) {
                return [];
            }

            $offset += $itemLength + 1;
            if ($item === $wantedItem) {
                $positions = [];
                for ($index = 0; $index < $count; ++$index) {
                    $positions[] = (self::number($associations, $offset + $index * $length, $length) ?? 0) & $mask;
                }

                return $positions;
            }
            $offset += $count * $length;
        }

        return [];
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
        foreach (self::boxes($content) as [$type, $child]) {
            if ($wantedType === $type) {
                yield $child;
            }
        }
    }

    /**
     * @return iterable<array{string, string}> type and content
     */
    private static function boxes(string $content): iterable
    {
        $offset = 0;
        while (null !== $box = self::header(\substr($content, $offset, 16), \strlen($content) - $offset)) {
            [$type, $headerLength, $length] = $box;
            yield [$type, \substr($content, $offset + $headerLength, $length - $headerLength)];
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

    /**
     * @param array{int, int} $dimensions
     *
     * @return array{int, int}
     */
    private static function cropped(array $dimensions, string $crop): array
    {
        [$width, $height] = $dimensions;
        [$cropWidth, $widthDivisor, $cropHeight, $heightDivisor] = \array_map(static fn (int $offset): int => self::number($crop, $offset, 4) ?? 0, [0, 4, 8, 12]);

        // The decoders refuse such a file.
        if (0 === $widthDivisor || 0 === $heightDivisor) {
            return $dimensions;
        }

        return [
            Numbers::clamp((int) \round($cropWidth / $widthDivisor), 1, $width),
            Numbers::clamp((int) \round($cropHeight / $heightDivisor), 1, $height),
        ];
    }

    private static function version(string $box): int
    {
        return self::number($box, 0, 1) ?? 0;
    }

    /**
     * @return int|null null when the bytes are missing
     */
    private static function number(string $bytes, int $offset, int $length): ?int
    {
        return \strlen($bytes) < $offset + $length ? null : (int) \hexdec(\bin2hex(\substr($bytes, $offset, $length)));
    }

    private static function integer(string $bytes, int $offset): int
    {
        return \ord($bytes[$offset]) << 24 | \ord($bytes[$offset + 1]) << 16 | \ord($bytes[$offset + 2]) << 8 | \ord($bytes[$offset + 3]);
    }
}
