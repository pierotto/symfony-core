<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;

/**
 * Types of files as they are accepted.
 *
 * @internal
 */
final class ImageType
{
    /**
     * Browsers do not display them, so they are only read.
     */
    public const array HEIF = ['image/heic', 'image/heif'];

    /**
     * AVIF is stored in the same boxes as HEIC.
     */
    public const array HEIF_CONTAINER = [
        'image/avif', 'image/avif-sequence', 'image/heic', 'image/heic-sequence', 'image/heif', 'image/heif-sequence',
    ];

    /**
     * Files of 16 × 16 pixels to try the decoders that are often packaged separately.
     */
    public const array SAMPLES = [
        'image/avif' => __DIR__ . '/Resources/sample.avif',
        'image/heic' => __DIR__ . '/Resources/sample.heic',
        'image/heif' => __DIR__ . '/Resources/sample.heic',
    ];

    public const array HEIF_EXTENSIONS = ['heic', 'heif'];

    /**
     * Storing them untouched next to processed images would be a surprise, so they are refused.
     */
    public const array NOT_PROCESSED = [
        'image/avif-sequence', 'image/bmp', 'image/gif', 'image/heic-sequence', 'image/heif-sequence', 'image/jp2',
        'image/jxl', 'image/svg+xml', 'image/tiff', 'image/vnd.adobe.photoshop', 'image/x-icon', 'image/x-ms-bmp',
    ];

    /**
     * @return ImageFormat|null null when the type is not processed
     */
    public static function storedFormat(string $mimeType): ?ImageFormat
    {
        return \in_array($mimeType, self::HEIF, true) ? ImageFormat::Jpeg : ImageFormat::tryFromMimeType($mimeType);
    }
}
