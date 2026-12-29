<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Utils\Numbers;
use Pierotto\SymfonyCore\Domain\Utils\Strings;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 *
 * @phpstan-import-type ImageConfig from ImageProfile
 *
 * @phpstan-type ProfileConfig array{max_size: scalar|null, mime_types: list<scalar|null>, max_pixels: scalar|null, directory?: scalar|null, path?: scalar|null, image?: ImageConfig}
 */
final readonly class UploadProfile
{
    private const array UNITS = ['' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3];

    /**
     * @param list<string> $mimeTypes
     */
    private function __construct(
        public string $name,
        public int $maxBytes,
        public array $mimeTypes,
        public ?int $maxPixels,
        public ?string $directory,
        public ?string $path,
        public ?ImageProfile $image,
    ) {
    }

    /**
     * @param ProfileConfig $config
     */
    public static function fromConfig(string $name, array $config): self
    {
        return new self(
            $name,
            self::bytes($config['max_size']) ?? throw self::invalid($name, 'max_size', $config['max_size'], 'a positive number of bytes or a size such as "5M"'),
            \array_map(static fn (mixed $type): string => Strings::lower((string) $type), $config['mime_types']),
            null === $config['max_pixels'] ? null : self::positiveInt($config['max_pixels']) ?? throw self::invalid($name, 'max_pixels', $config['max_pixels'], 'a positive whole number'),
            !\array_key_exists('directory', $config) ? null : self::directory($config['directory']) ?? throw self::invalid($name, 'directory', $config['directory'], 'an absolute path'),
            \array_key_exists('path', $config) ? (string) $config['path'] : null,
            isset($config['image']) ? ImageProfile::fromConfig($name, $config['image']) : null,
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
        $bytes = null === $number ? null : $number * self::UNITS[Strings::upper($matches[2])];

        return \is_int($bytes) ? $bytes : null;
    }

    private static function positiveInt(mixed $value): ?int
    {
        return \is_scalar($value) && 1 === \preg_match('/\A\s*\+?[1-9]\d*\s*\z/', (string) $value) ? Numbers::intOrNull($value) : null;
    }

    private static function directory(mixed $value): ?string
    {
        if (!\is_string($value) || !Path::isAbsolute($value) || !Path::isLocal($value) || \str_contains($value, "\0")) {
            return null;
        }

        // Path::canonicalize() would also remove "..", which after a symlink leads to another directory.
        $directory = \rtrim($value, '/');

        return '' === $directory ? null : $directory;
    }
}
