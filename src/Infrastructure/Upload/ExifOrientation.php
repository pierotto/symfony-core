<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;

/**
 * The EXIF extension of PHP does not read PNG and WebP.
 * Works with bytes, so the string functions are native.
 *
 * @internal
 */
final class ExifOrientation
{
    private const int MAX_CHUNKS = 10_000;
    private const int MAX_LENGTH = 8 * 1024 ** 2;
    private const string HEADER = "Exif\0\0";
    private const int TAG = 0x0112;

    /**
     * @return int from 1 to 8, 1 is upright and also stands for a type without EXIF of its own
     */
    public static function read(string $path, string $mimeType): int
    {
        foreach (self::exif($path, $mimeType) as $exif) {
            // Some programs write the header of JPEG into WebP too.
            return self::find(\str_starts_with($exif, self::HEADER) ? \substr($exif, 6) : $exif);
        }

        return 1;
    }

    /**
     * @return iterable<string>
     */
    private static function exif(string $path, string $mimeType): iterable
    {
        // Filesystem::readFile() would load the whole photo because of its header.
        $file = @\fopen($path, 'r');
        if (false === $file) {
            return [];
        }

        return match (ImageFormat::tryFromMimeType($mimeType)) {
            ImageFormat::Jpeg => self::jpegSegments($file),
            ImageFormat::Png => self::sizedChunks($file, 8, 'Nlength/a4type', 'eXIf', static fn (int $length): int => $length + 4),
            ImageFormat::Webp => self::sizedChunks($file, 12, 'a4type/Vlength', 'EXIF', static fn (int $length): int => $length + $length % 2),
            default => [],
        };
    }

    /**
     * @param resource $file
     *
     * @return iterable<string>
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

            if ($length > 0 && "\xE1" === $header[1]) {
                $content = (string) \stream_get_contents($file, $length);
                // The same segment may hold XMP instead.
                if (\str_starts_with($content, self::HEADER)) {
                    yield $content;
                }
            } else {
                \fseek($file, $length, \SEEK_CUR);
            }
        }
    }

    /**
     * @param resource $file
     * @param \Closure(int): int $paddedLength
     *
     * @return iterable<string>
     */
    private static function sizedChunks(mixed $file, int $offset, string $headerFormat, string $wantedType, \Closure $paddedLength): iterable
    {
        for ($count = 0; $count < self::MAX_CHUNKS && 0 === \fseek($file, $offset); ++$count) {
            $header = (string) \fread($file, 8);
            if (\strlen($header) < 8) {
                return;
            }

            /** @var array{type: string, length: int} $chunk */
            $chunk = \unpack($headerFormat, $header);
            if ($wantedType === $chunk['type'] && $chunk['length'] > 0 && $chunk['length'] <= self::MAX_LENGTH) {
                yield (string) \stream_get_contents($file, $chunk['length']);
            }
            $offset += 8 + $paddedLength($chunk['length']);
        }
    }

    private static function find(string $tiff): int
    {
        $isLittleEndian = \str_starts_with($tiff, 'II');
        $short = static fn (int $offset): int => self::integer(\substr($tiff, $offset, 2), $isLittleEndian);
        $directory = self::integer(\substr($tiff, 4, 4), $isLittleEndian);

        for ($index = 0, $count = $short($directory); $index < $count; ++$index) {
            $entry = $directory + 2 + 12 * $index;
            if (self::TAG === $short($entry)) {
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
