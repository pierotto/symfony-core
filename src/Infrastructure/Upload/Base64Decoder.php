<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Exception\FileStorageException;
use Pierotto\SymfonyCore\Domain\Exception\FileTooLargeException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidBase64Exception;

/**
 * Decodes in chunks into a temporary file, the decoded content is never in memory as a whole.
 * Works with bytes, so the string functions are native.
 *
 * @internal
 */
final class Base64Decoder
{
    private const int CHUNK_LENGTH = 1_048_576;
    private const array WHITESPACE = [' ', "\t", "\r", "\n"];

    /**
     * @return resource a file that PHP deletes with the last reference to it
     */
    public static function decode(string $content, int $maxBytes): mixed
    {
        $start = self::startOfData($content);

        if (self::decodedSize($content, $start) > $maxBytes) {
            throw new FileTooLargeException($maxBytes);
        }

        $file = @\tmpfile();
        if (false === $file) {
            throw new FileStorageException('A temporary file cannot be created.');
        }

        $pending = '';
        $isPadded = false;
        for ($offset = $start, $length = \strlen($content); $offset < $length; $offset += self::CHUNK_LENGTH) {
            $chunk = \str_replace(self::WHITESPACE, '', \substr($content, $offset, self::CHUNK_LENGTH));

            // base64_decode() sees one chunk only, so it cannot tell that data follow the padding.
            if ($isPadded && '' !== \trim($chunk, '=')) {
                throw new InvalidBase64Exception();
            }

            $isPadded = $isPadded || \str_contains($chunk, '=');
            $pending .= $chunk;
            $decodableLength = \strlen($pending) - \strlen($pending) % 4;
            self::write($file, \substr($pending, 0, $decodableLength));
            $pending = \substr($pending, $decodableLength);
        }
        self::write($file, $pending);

        return $file;
    }

    private static function startOfData(string $content): int
    {
        if (0 !== \strncasecmp($content, 'data:', 5)) {
            return 0;
        }

        if (1 !== \preg_match('/\A[^,]{0,1000};base64,/i', $content, $matches)) {
            throw new InvalidBase64Exception();
        }

        return \strlen($matches[0]);
    }

    private static function decodedSize(string $content, int $start): int
    {
        $length = \strlen($content) - $start;
        foreach (self::WHITESPACE as $character) {
            $length -= \substr_count($content, $character, $start);
        }

        // More than two are invalid, they must not make the content look smaller.
        $length -= \min(2, \substr_count($content, '=', $start));

        return \intdiv($length, 4) * 3 + \intdiv($length % 4 * 3, 4);
    }

    /**
     * @param resource $file
     */
    private static function write(mixed $file, string $base64): void
    {
        $decoded = \base64_decode($base64, true);
        if (false === $decoded) {
            throw new InvalidBase64Exception();
        }

        if (\strlen($decoded) !== @\fwrite($file, $decoded)) {
            throw new FileStorageException('The temporary file cannot be written.');
        }
    }
}
