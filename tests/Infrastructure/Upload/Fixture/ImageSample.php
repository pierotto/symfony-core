<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture;

/**
 * Images of 64 × 32 pixels: red and green at the top, blue and white at the bottom.
 */
final class ImageSample
{
    public const int WIDTH = 64;
    public const int HEIGHT = 32;
    public const array COLORS = [[200, 60, 60], [60, 150, 60], [60, 60, 200], [240, 240, 240]];

    /**
     * Every kind of metadata holds this text.
     */
    public const string SECRET = 'SECRET';

    public static function quadrants(int $width = self::WIDTH, int $height = self::HEIGHT): \Imagick
    {
        $image = new \Imagick();
        $image->newImage($width, $height, 'white');
        $image->setImageDepth(8);
        $draw = new \ImagickDraw();
        foreach (self::COLORS as $index => $color) {
            $left = $index % 2 * \intdiv($width, 2);
            $top = \intdiv($index, 2) * \intdiv($height, 2);
            $draw->setFillColor(\sprintf('rgb(%d,%d,%d)', ...$color));
            $draw->rectangle($left, $top, $left + \intdiv($width, 2) - 1, $top + \intdiv($height, 2) - 1);
        }
        $image->drawImage($draw);

        return $image;
    }

    /**
     * @param string $format one that ImageMagick knows, such as "jpeg" or "png8"
     */
    public static function encode(\Imagick $image, string $format): string
    {
        $image->setImageFormat($format);
        $image->setImageCompressionQuality(95);

        return $image->getImageBlob();
    }

    /**
     * The pixels are turned so that the image looks like the others once the orientation is applied.
     *
     * @param int<0, 8> $orientation
     */
    public static function oriented(string $format, int $orientation): string
    {
        $image = self::quadrants();
        if (\in_array($orientation, [2, 5, 7], true)) {
            $image->flopImage();
        }
        if (4 === $orientation) {
            $image->flipImage();
        }
        $image->rotateImage('white', [3 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0);

        return self::withMetadata($image, $format, $orientation);
    }

    /**
     * @param int<0, 8> $orientation
     */
    public static function withMetadata(\Imagick $image, string $format, int $orientation = 1): string
    {
        $image->setImageFormat($format);
        // ImageMagick writes this value into the EXIF.
        $image->setImageOrientation($orientation);
        $image->profileImage('exif', "Exif\0\0" . self::exif($orientation));
        $image->profileImage('xmp', '<x:xmpmeta xmlns:x="adobe:ns:meta/"><!-- ' . self::SECRET . ' --></x:xmpmeta>');
        if ('jpeg' === $format) {
            $image->profileImage('iptc', "\x1C\x02\x78\0\x06" . self::SECRET);
        }
        $image->setImageProperty('comment', self::SECRET);
        $image->setImageProperty('Author', self::SECRET);

        return self::encode($image, $format);
    }

    public static function colorProfile(string $name): string
    {
        return (string) \file_get_contents(__DIR__ . '/' . $name . '.icc');
    }

    /**
     * An orientation, a description and a GPS directory with the name of its method.
     */
    private static function exif(int $orientation): string
    {
        $text = self::SECRET . "\0";
        $textLength = \strlen($text);
        $entries = \pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . \pack('vvVV', 0x010E, 2, $textLength, 50) . \pack('vvVV', 0x8825, 4, 1, 57);

        return "II*\0" . \pack('Vv', 8, 3) . $entries . \pack('V', 0) . $text
            . \pack('v', 1) . \pack('vvVV', 0x001B, 7, $textLength, 75) . \pack('V', 0) . $text;
    }
}
