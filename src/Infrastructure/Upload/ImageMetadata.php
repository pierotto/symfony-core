<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;

/**
 * Finds the orientation and the colour profile. The EXIF extension reads only some of the formats, and GD neither value.
 * Works with bytes, so the string functions are native.
 *
 * @internal
 */
final class ImageMetadata
{
    private const int MAX_CHUNKS = 10_000;
    private const int MAX_LENGTH = 8 * 1024 ** 2;
    private const string EXIF_HEADER = "Exif\0\0";
    private const string JPEG_PROFILE_HEADER = "ICC_PROFILE\0";
    private const int ORIENTATION_TAG = 0x0112;

    /**
     * @return int from 1 to 8 as in EXIF, 1 is upright
     */
    public static function orientation(string $path, string $mimeType): int
    {
        if (\in_array($mimeType, ImageType::HEIF_CONTAINER, true)) {
            return HeifProperties::orientation($path);
        }

        foreach (self::chunks($path, $mimeType) as [$type, $content]) {
            if ('eXIf' === $type || 'EXIF' === $type || ("\xE1" === $type && \str_starts_with($content, self::EXIF_HEADER))) {
                // Some programs write the header of JPEG into WebP too.
                return self::exifOrientation(\str_starts_with($content, self::EXIF_HEADER) ? \substr($content, 6) : $content);
            }
        }

        return 1;
    }

    public static function colorProfile(string $path, string $mimeType): ?string
    {
        if (\in_array($mimeType, ImageType::HEIF_CONTAINER, true)) {
            return HeifProperties::colorProfile($path);
        }

        $parts = [];
        foreach (self::chunks($path, $mimeType) as [$type, $content]) {
            if ('ICCP' === $type) {
                return $content;
            }
            if ('iCCP' === $type) {
                // A name, a zero byte and the compression method come first.
                $profile = @\gzuncompress(\substr($content, (int) \strpos($content, "\0") + 2), self::MAX_LENGTH);

                return false === $profile ? null : $profile;
            }
            if ("\xE2" === $type && \str_starts_with($content, self::JPEG_PROFILE_HEADER) && \strlen($content) > 14) {
                $parts[\ord($content[12])] = \substr($content, 14);
            }
        }
        \ksort($parts);

        return [] === $parts ? null : \implode('', $parts);
    }

    /**
     * @return iterable<array{string, string}> type and content
     */
    private static function chunks(string $path, string $mimeType): iterable
    {
        // Filesystem::readFile() would load the whole photo because of its header.
        $file = @\fopen($path, 'r');
        if (false === $file) {
            return [];
        }

        return match (ImageFormat::tryFromMimeType($mimeType)) {
            ImageFormat::Jpeg => self::jpegSegments($file),
            ImageFormat::Png => self::sizedChunks($file, 8, 'Nlength/a4type', ['iCCP', 'eXIf'], static fn (int $length): int => $length + 4),
            ImageFormat::Webp => self::sizedChunks($file, 12, 'a4type/Vlength', ['ICCP', 'EXIF'], static fn (int $length): int => $length + $length % 2),
            default => [],
        };
    }

    /**
     * @param resource $file
     *
     * @return iterable<array{string, string}>
     */
    private static function jpegSegments(mixed $file): iterable
    {
        \fseek($file, 2);
        for ($count = 0; $count < self::MAX_CHUNKS; ++$count) {
            $header = (string) \fread($file, 4);
            // The compressed data follow after "start of scan".
            if (\strlen($header) < 4 || "\xFF" !== $header[0] || "\xDA" === $header[1]) {
                return;
            }

            $length = (\ord($header[2]) << 8 | \ord($header[3])) - 2;
            if ($length < 0) {
                return;
            }

            if ($length > 0 && \in_array($header[1], ["\xE1", "\xE2"], true)) {
                yield [$header[1], (string) \stream_get_contents($file, $length)];
            } else {
                \fseek($file, $length, \SEEK_CUR);
            }
        }
    }

    /**
     * @param resource $file
     * @param list<string> $wantedTypes
     * @param \Closure(int): int $paddedLength
     *
     * @return iterable<array{string, string}>
     */
    private static function sizedChunks(mixed $file, int $offset, string $headerFormat, array $wantedTypes, \Closure $paddedLength): iterable
    {
        for ($count = 0; $count < self::MAX_CHUNKS && 0 === \fseek($file, $offset); ++$count) {
            $header = (string) \fread($file, 8);
            if (\strlen($header) < 8) {
                return;
            }

            /** @var array{type: string, length: int} $chunk */
            $chunk = \unpack($headerFormat, $header);
            if (\in_array($chunk['type'], $wantedTypes, true) && $chunk['length'] > 0 && $chunk['length'] <= self::MAX_LENGTH) {
                yield [$chunk['type'], (string) \stream_get_contents($file, $chunk['length'])];
            }
            $offset += 8 + $paddedLength($chunk['length']);
        }
    }

    private static function exifOrientation(string $tiff): int
    {
        $isLittleEndian = \str_starts_with($tiff, 'II');
        $short = static fn (int $offset): int => self::integer(\substr($tiff, $offset, 2), $isLittleEndian);
        $directory = self::integer(\substr($tiff, 4, 4), $isLittleEndian);

        for ($index = 0, $count = $short($directory); $index < $count; ++$index) {
            $entry = $directory + 2 + 12 * $index;
            if (self::ORIENTATION_TAG === $short($entry)) {
                $orientation = $short($entry + 8);

                return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
            }
        }

        return 1;
    }

    /**
     * Bytes missing at the end of the data count as zero.
     */
    private static function integer(string $bytes, bool $isLittleEndian): int
    {
        return (int) \hexdec(\bin2hex($isLittleEndian ? \strrev($bytes) : $bytes));
    }
}
