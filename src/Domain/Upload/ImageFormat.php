<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Upload;

enum ImageFormat: string
{
    case Jpeg = 'jpeg';
    case Png = 'png';
    case Webp = 'webp';
    case Avif = 'avif';

    public static function tryFromMimeType(string $mimeType): ?self
    {
        return \array_find(self::cases(), static fn (self $format): bool => $format->mimeType() === $mimeType);
    }

    public function mimeType(): string
    {
        return match ($this) {
            self::Jpeg => 'image/jpeg',
            self::Png => 'image/png',
            self::Webp => 'image/webp',
            self::Avif => 'image/avif',
        };
    }

    public function extension(): string
    {
        return match ($this) {
            self::Jpeg => 'jpg',
            self::Png => 'png',
            self::Webp => 'webp',
            self::Avif => 'avif',
        };
    }
}
