<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

/**
 * GD ignores colour profiles, so a photo in Display P3 or Adobe RGB would lose its saturation.
 * Reads the profiles of ISO 15076-1 made of a matrix and curves, which cameras and phones use. Others are left alone.
 * Works with bytes, so the string functions are native.
 *
 * @internal
 */
final class GdColorConverter
{
    /**
     * From the D50 XYZ of a profile to linear sRGB.
     */
    private const array XYZ_TO_SRGB = [
        [3.1338561, -1.6168667, -0.4906146],
        [-0.9787684, 1.9161415, 0.0334540],
        [0.0719453, -0.2289914, 1.4052427],
    ];

    private const int STEPS = 8192;
    private const array SAMPLES = [0, 64, 128, 192, 255];

    public static function toSrgb(\GdImage $image, string $profile): void
    {
        $curves = [];
        $columns = [];
        foreach (['r', 'g', 'b'] as $channel) {
            $curve = self::curve(self::tag($profile, $channel . 'TRC'));
            $column = self::numbers(self::tag($profile, $channel . 'XYZ'), 8, 3);
            if (null === $curve || null === $column) {
                return;
            }
            $curves[] = $curve;
            $columns[] = $column;
        }

        $convert = self::converter($curves, self::matrix($columns));
        if (self::changesNothing($convert)) {
            return;
        }

        $width = \imagesx($image);
        $height = \imagesy($image);
        $previous = $converted = -1;
        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $color = (int) \imagecolorat($image, $x, $y);
                if ($color !== $previous) {
                    $previous = $color;
                    $converted = $color & 0x7F000000 | $convert($color);
                }
                \imagesetpixel($image, $x, $y, $converted);
            }
        }
    }

    /**
     * @param list<list<float>> $curves
     * @param list<list<float>> $matrix
     *
     * @return \Closure(int): int
     */
    private static function converter(array $curves, array $matrix): \Closure
    {
        [$red, $green, $blue] = $curves;
        [[$rr, $rg, $rb], [$gr, $gg, $gb], [$br, $bg, $bb]] = $matrix;
        $encoded = [];
        for ($step = 0; $step <= self::STEPS; ++$step) {
            $linear = $step / self::STEPS;
            $encoded[] = (int) \round(255 * ($linear <= 0.0031308 ? 12.92 * $linear : 1.055 * $linear ** (1 / 2.4) - 0.055));
        }

        return static function (int $color) use ($red, $green, $blue, $rr, $rg, $rb, $gr, $gg, $gb, $br, $bg, $bb, $encoded): int {
            $r = $red[$color >> 16 & 0xFF];
            $g = $green[$color >> 8 & 0xFF];
            $b = $blue[$color & 0xFF];
            $outR = (int) ($rr * $r + $rg * $g + $rb * $b);
            $outG = (int) ($gr * $r + $gg * $g + $gb * $b);
            $outB = (int) ($br * $r + $bg * $g + $bb * $b);

            // Numbers::clamp() for every channel of every pixel would take longer than the conversion itself.
            return $encoded[$outR < 0 ? 0 : ($outR > self::STEPS ? self::STEPS : $outR)] << 16
                | $encoded[$outG < 0 ? 0 : ($outG > self::STEPS ? self::STEPS : $outG)] << 8
                | $encoded[$outB < 0 ? 0 : ($outB > self::STEPS ? self::STEPS : $outB)];
        };
    }

    /**
     * @param \Closure(int): int $convert
     */
    private static function changesNothing(\Closure $convert): bool
    {
        foreach (self::SAMPLES as $red) {
            foreach (self::SAMPLES as $green) {
                foreach (self::SAMPLES as $blue) {
                    $converted = $convert($red << 16 | $green << 8 | $blue);
                    $difference = \max(
                        \abs(($converted >> 16) - $red),
                        \abs(($converted >> 8 & 0xFF) - $green),
                        \abs(($converted & 0xFF) - $blue),
                    );
                    if ($difference > 2) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * @param list<list<float>> $columns
     *
     * @return list<list<float>>
     */
    private static function matrix(array $columns): array
    {
        return \array_map(
            static fn (array $row): array => \array_map(
                static fn (array $column): float => self::STEPS * ($row[0] * $column[0] + $row[1] * $column[1] + $row[2] * $column[2]),
                $columns,
            ),
            self::XYZ_TO_SRGB,
        );
    }

    /**
     * @return list<float>|null linear value of each of the 256 encoded ones
     */
    private static function curve(string $tag): ?array
    {
        $function = match (\substr($tag, 0, 4)) {
            'curv' => self::sampledCurve($tag),
            'para' => self::parametricCurve($tag),
            default => null,
        };

        return null === $function ? null : \array_map(static fn (int $value): float => $function($value / 255), \range(0, 255));
    }

    /**
     * @return (\Closure(float): float)|null
     */
    private static function sampledCurve(string $tag): ?\Closure
    {
        $count = self::unpack('N', $tag, 8, 4)[0] ?? null;
        if (null === $count || \strlen($tag) < 12 + 2 * $count) {
            return null;
        }

        /** @var list<int> $points */
        $points = \array_values(\unpack('n*', \substr($tag, 12, 2 * $count)) ?: []);
        if ($count < 2) {
            $gamma = ($points[0] ?? 256) / 256;

            return static fn (float $x): float => $x ** $gamma;
        }

        return static function (float $x) use ($points, $count): float {
            $position = $x * ($count - 1);
            $index = (int) $position;
            $next = $points[$index + 1] ?? $points[$index];

            return ($points[$index] + ($next - $points[$index]) * ($position - $index)) / 65535;
        };
    }

    /**
     * @return (\Closure(float): float)|null
     */
    private static function parametricCurve(string $tag): ?\Closure
    {
        $type = self::unpack('n', $tag, 8, 2)[0] ?? -1;
        $counts = [1, 3, 4, 5, 7];
        $parameters = isset($counts[$type]) ? self::numbers($tag, 12, $counts[$type]) : null;
        if (null === $parameters) {
            return null;
        }

        [$g, $a, $b, $c, $d, $e, $f] = [...$parameters, ...\array_fill(0, 7, 0.0)];

        return match ($type) {
            0 => static fn (float $x): float => $x ** $g,
            1 => static fn (float $x): float => $a * $x + $b >= 0 ? ($a * $x + $b) ** $g : 0.0,
            2 => static fn (float $x): float => ($a * $x + $b >= 0 ? ($a * $x + $b) ** $g : 0.0) + $c,
            default => static fn (float $x): float => $x >= $d ? \max(0.0, $a * $x + $b) ** $g + $e : $c * $x + $f,
        };
    }

    private static function tag(string $profile, string $name): string
    {
        $count = self::unpack('N', $profile, 128, 4)[0] ?? 0;
        for ($index = 0; $index < \min($count, 100); ++$index) {
            $entry = 132 + 12 * $index;
            if (\substr($profile, $entry, 4) === $name) {
                [$offset, $length] = self::unpack('N2', $profile, $entry + 4, 8) ?? [0, 0];

                return \substr($profile, $offset, $length);
            }
        }

        return '';
    }

    /**
     * @return list<float>|null numbers of the type s15Fixed16
     */
    private static function numbers(string $bytes, int $offset, int $count): ?array
    {
        $integers = self::unpack('N' . $count, $bytes, $offset, 4 * $count);

        return null === $integers ? null : \array_map(static fn (int $number): float => ($number >= 1 << 31 ? $number - (1 << 32) : $number) / 65536, $integers);
    }

    /**
     * @return list<int>|null
     */
    private static function unpack(string $format, string $bytes, int $offset, int $length): ?array
    {
        if (\strlen($bytes) < $offset + $length) {
            return null;
        }

        /** @var array<int> $numbers */
        $numbers = \unpack($format, $bytes, $offset) ?: [];

        return \array_values($numbers);
    }
}
