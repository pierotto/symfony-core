<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

/**
 * Files the package needs at run time.
 *
 * @internal
 */
final class ImageResources
{
    /**
     * ImageMagick converts between two profiles and has none to offer as the target.
     */
    public const string SRGB_PROFILE = self::DIRECTORY . 'srgb.icc';

    /**
     * Images of 16 × 16 pixels by their type. The only reliable way to find out whether the server decodes it:
     * ImageMagick lists HEIC without its decoder too, and a server that decodes a type may not encode it.
     */
    public const array CODEC_CHECKS = [
        'image/avif' => self::DIRECTORY . 'codec-check.avif',
        'image/heic' => self::DIRECTORY . 'codec-check.heic',
        'image/heif' => self::DIRECTORY . 'codec-check.heic',
    ];

    private const string DIRECTORY = __DIR__ . '/../../../resources/';
}
