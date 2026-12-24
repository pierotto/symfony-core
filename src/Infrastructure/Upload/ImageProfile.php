<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Intervention\Image\Direction;
use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Mime\MimeTypes;

/**
 * @internal
 *
 * @phpstan-type VariantConfig array{width: int|null, height: int|null, scales: list<int>, formats: list<string>}
 * @phpstan-type ImageConfig array{driver: string, keep_original: bool, format: string|null, max_width: int|null, max_height: int|null, quality: array<string, int>, variant_path: string, formats: list<string>, skip_full_size: bool, variants: array<string, VariantConfig>}
 */
final readonly class ImageProfile
{
    public const string ORIGINAL_FORMAT = 'original';

    /**
     * @param array<string, int> $quality by the value of the format
     * @param list<VariantProfile> $variants
     */
    private function __construct(
        public ImageDriver $driver,
        public bool $keepOriginal,
        public ?ImageFormat $format,
        public ?int $maxWidth,
        public ?int $maxHeight,
        public array $quality,
        public string $variantPath,
        public bool $skipFullSize,
        public array $variants,
    ) {
    }

    /**
     * @param ImageConfig $config
     */
    public static function fromConfig(string $name, array $config): self
    {
        $variants = [];
        foreach ($config['variants'] as $variantName => $variant) {
            $formats = [] === $variant['formats'] ? $config['formats'] : $variant['formats'];
            $variants[] = new VariantProfile(
                (string) $variantName,
                $variant['width'],
                $variant['height'],
                [] === $variant['scales'] ? [1] : $variant['scales'],
                \array_map(ImageFormat::tryFrom(...), $formats),
            );
        }

        $profile = new self(
            ImageDriver::from($config['driver']),
            $config['keep_original'],
            null === $config['format'] ? null : ImageFormat::from($config['format']),
            $config['max_width'],
            $config['max_height'],
            $config['quality'],
            $config['variant_path'],
            $config['skip_full_size'],
            $variants,
        );
        $profile->assertConsistent($name);

        return $profile;
    }

    /**
     * What needs the rest of the profile, so only the build of the container checks it.
     *
     * @param list<string> $mimeTypes
     */
    public function assertFits(string $name, array $mimeTypes, PathTemplate $path): void
    {
        // Version 3 does not have this one.
        if (!\enum_exists(Direction::class)) {
            throw self::invalid($name, '', 'needs intervention/image 4.4. Run "composer require intervention/image:^4.4"');
        }

        if ([] !== $refused = \array_intersect($mimeTypes, ImageType::NOT_PROCESSED)) {
            throw self::invalid($name, '', \sprintf('cannot process %s, accept it in a profile of its own', \implode(', ', $refused)));
        }

        if ([] === $this->originalExtensions($mimeTypes)) {
            throw self::invalid($name, '', 'needs at least one type of image in "mime_types"');
        }

        if (ImageDriver::Gd === $this->driver && [] !== $unreadable = \array_intersect($mimeTypes, ImageType::HEIF)) {
            throw self::invalid($name, '.driver', \sprintf('cannot be "gd", which does not read %s', \implode(', ', $unreadable)));
        }

        if (\str_contains($this->variantPath, '{folder}') && null === $path->fixedName()) {
            throw self::invalid($name, '.variant_path', 'may use {folder} only when "path" ends with a fixed name, such as "{hash}/original". Originals in one folder would share their variants');
        }

        $variantPaths = new VariantPaths($path, $this);
        foreach ($this->variants as $variant) {
            $sharedExtensions = \array_intersect($this->variantExtensions($mimeTypes, $variant), $this->originalExtensions($mimeTypes));
            if ([] !== $sharedExtensions && $variantPaths->coversOriginal($variant->name)) {
                throw self::invalid($name, '.variants.' . $variant->name, 'would have the same path as the original. Give it another name, or "formats" the original never has');
            }
        }
    }

    public function storedFormat(string $mimeType): ?ImageFormat
    {
        $format = ImageType::storedFormat($mimeType);

        return null === $format ? null : $this->format ?? $format;
    }

    /**
     * @param list<string> $mimeTypes
     *
     * @return list<string>
     */
    private function variantExtensions(array $mimeTypes, VariantProfile $variant): array
    {
        $extensions = [];
        foreach ($variant->formats as $format) {
            $formats = null === $format ? \array_filter(\array_map($this->storedFormat(...), $mimeTypes)) : [$format];
            foreach ($formats as $variantFormat) {
                $extensions[] = $variantFormat->extension();
            }
        }

        return $extensions;
    }

    /**
     * @param list<string> $mimeTypes
     *
     * @return list<string>
     */
    private function originalExtensions(array $mimeTypes): array
    {
        $extensions = [];
        foreach ($mimeTypes as $mimeType) {
            $format = $this->storedFormat($mimeType);
            if (null !== $format) {
                $extensions[] = $this->keepOriginal ? new MimeTypes()->getExtensions($mimeType)[0] : $format->extension();
            }
        }

        return $extensions;
    }

    private function assertConsistent(string $name): void
    {
        if ($this->keepOriginal && (null !== $this->format || null !== $this->maxWidth || null !== $this->maxHeight)) {
            throw self::invalid($name, '.keep_original', 'cannot be combined with "format", "max_width" and "max_height"');
        }

        if (!VariantPaths::isValidTemplate($this->variantPath)) {
            throw self::invalid($name, '.variant_path', 'must be a relative path without an extension with either {path} or {folder}, then {variant} and optionally {scale}, such as "{path}_{variant}{scale}"');
        }

        foreach ($this->variants as $variant) {
            $option = '.variants.' . $variant->name;
            $isFullSize = null === $variant->maxWidth && null === $variant->maxHeight;

            if (!VariantPaths::isValidName($variant->name)) {
                throw self::invalid($name, $option, 'must have a name of ASCII letters, digits, "-" and "_" only');
            }

            if ([1] !== $variant->scales) {
                if (!\str_contains($this->variantPath, '{scale}')) {
                    throw self::invalid($name, $option, 'has "scales", which need {scale} in "variant_path"');
                }

                if ($isFullSize) {
                    throw self::invalid($name, $option, 'has "scales", which need "width" or "height"');
                }
            }

            if ($isFullSize && $this->skipFullSize) {
                throw self::invalid($name, $option, 'needs "width" or "height", "skip_full_size" would always skip it');
            }
        }
    }

    private static function invalid(string $name, string $option, string $problem): InvalidConfigurationException
    {
        return new InvalidConfigurationException(\sprintf('"symfony_core.uploads.%s.image%s" %s.', $name, $option, $problem));
    }
}
