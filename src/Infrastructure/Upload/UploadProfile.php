<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * @internal
 *
 * @phpstan-type ProfileConfig array{max_size: scalar|null, mime_types: list<scalar|null>, max_pixels: scalar|null, directory: scalar|null, path: scalar|null}
 */
final readonly class UploadProfile
{
    private const array UNITS = ['' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3];

    /**
     * @param list<string> $mimeTypes
     */
    private function __construct(
        public int $maxBytes,
        public array $mimeTypes,
        public ?int $maxPixels,
        public string $directory,
        public string $path,
    ) {
    }

    /**
     * @param ProfileConfig $config
     */
    public static function fromConfig(string $name, array $config): self
    {
        return new self(
            self::bytes($config['max_size']) ?? throw self::invalid($name, 'max_size', $config['max_size'], 'a positive number of bytes or a size such as "5M"'),
            \array_map(static fn (mixed $type): string => \strtolower((string) $type), $config['mime_types']),
            null === $config['max_pixels'] ? null : self::positiveInt($config['max_pixels']) ?? throw self::invalid($name, 'max_pixels', $config['max_pixels'], 'a positive whole number'),
            self::directory($config['directory']) ?? throw self::invalid($name, 'directory', $config['directory'], 'an absolute path'),
            (string) $config['path'],
        );
    }

    public static function invalid(string $name, string $option, mixed $value, string $expected): InvalidConfigurationException
    {
        return new InvalidConfigurationException(\sprintf('The value %s of "symfony_core.uploads.%s.%s" is not %s.', \var_export($value, true), $name, $option, $expected));
    }

    private static function bytes(mixed $value): ?int
    {
        if (!\is_int($value) && !\is_string($value)) {
            return null;
        }

        if (1 !== \preg_match('/\A(\d+)([KMG]?)\z/i', (string) $value, $matches)) {
            return null;
        }

        $number = self::positiveInt($matches[1]);
        $bytes = null === $number ? null : $number * self::UNITS[\strtoupper($matches[2])];

        return \is_int($bytes) ? $bytes : null;
    }

    private static function positiveInt(mixed $value): ?int
    {
        $number = \is_bool($value) ? false : \filter_var($value, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return false === $number ? null : $number;
    }

    private static function directory(mixed $value): ?string
    {
        if (!\is_string($value) || !\str_starts_with($value, '/') || \str_contains($value, "\0")) {
            return null;
        }

        $directory = \rtrim($value, '/');

        return '' === $directory ? null : $directory;
    }
}
