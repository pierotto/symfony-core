<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

/**
 * The value is also the name of the PHP extension.
 *
 * @internal
 */
enum ImageDriver: string
{
    case Imagick = 'imagick';
    case Gd = 'gd';

    public function engine(): ImageEngineInterface
    {
        return match ($this) {
            self::Imagick => new ImagickEngine(),
            self::Gd => new GdEngine(),
        };
    }
}
