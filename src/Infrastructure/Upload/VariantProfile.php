<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;

/**
 * @internal
 */
final readonly class VariantProfile
{
    /**
     * @param list<int> $scales
     * @param list<ImageFormat|null> $formats null is the format of the original
     */
    public function __construct(
        public string $name,
        public ?int $maxWidth,
        public ?int $maxHeight,
        public array $scales,
        public array $formats,
    ) {
    }

    /**
     * @return array{int, int}|null null when the original is too small for the scale
     */
    public function dimensions(int $width, int $height, int $scale): ?array
    {
        $ratio = self::ratio($width, $height, $this->maxWidth, $this->maxHeight, $scale);

        return $scale > 1 && $ratio > 1 ? null : self::shrink($width, $height, $ratio);
    }

    /**
     * @return array{int, int} dimensions that fit into the box, never larger than the given ones
     */
    public static function fit(int $width, int $height, ?int $maxWidth, ?int $maxHeight): array
    {
        return self::shrink($width, $height, self::ratio($width, $height, $maxWidth, $maxHeight, 1));
    }

    private static function ratio(int $width, int $height, ?int $maxWidth, ?int $maxHeight, int $scale): float
    {
        return \min(
            null === $maxWidth ? \INF : $maxWidth * $scale / $width,
            null === $maxHeight ? \INF : $maxHeight * $scale / $height,
        );
    }

    /**
     * @return array{int, int}
     */
    private static function shrink(int $width, int $height, float $ratio): array
    {
        return $ratio >= 1
            ? [$width, $height]
            : [\max(1, (int) \round($width * $ratio)), \max(1, (int) \round($height * $ratio))];
    }
}
