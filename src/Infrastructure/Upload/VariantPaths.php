<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;
use Symfony\Component\Filesystem\Path;

/**
 * Two originals must never share the file of a variant, and a variant must never be taken for an original.
 *
 * @internal
 */
final readonly class VariantPaths
{
    public const int MAX_SCALE = 4;

    private const string NAME = '[A-Za-z0-9_-]+';
    private const string PLACEHOLDER = '\{(?:path|folder|variant|scale)\}';
    private const string PART = '(?:[A-Za-z0-9_-]|' . self::PLACEHOLDER . ')(?:[A-Za-z0-9._-]|' . self::PLACEHOLDER . ')*';

    public function __construct(private PathTemplate $original, private ImageProfile $profile)
    {
    }

    public static function isValidName(string $name): bool
    {
        return 1 === \preg_match('/\A' . self::NAME . '\z/', $name);
    }

    public static function isValidTemplate(string $template): bool
    {
        return 1 === \preg_match('~\A(?:' . self::PART . '/)*' . self::PART . '\z~', $template)
            && 1 === \substr_count($template, '{path}') + \substr_count($template, '{folder}')
            && 1 === \preg_match('~\A[^{]*\{(?:path|folder)\}~', $template)
            && 1 === \substr_count($template, '{variant}')
            && \substr_count($template, '{scale}') <= 1;
    }

    /**
     * @return list<VariantFile> each path only once
     */
    public function files(string $originalPath, ImageFormat $originalFormat): array
    {
        $files = [];
        foreach ($this->profile->variants as $variant) {
            foreach ($variant->scales as $scale) {
                foreach ($variant->formats as $format) {
                    $format ??= $originalFormat;
                    $path = $this->withoutExtension(self::stem($originalPath), $variant->name, $scale) . '.' . $format->extension();
                    if ($path !== $originalPath) {
                        $files[$path] ??= new VariantFile($variant, $scale, $format, $path);
                    }
                }
            }
        }

        return \array_values($files);
    }

    /**
     * Paths that belong to the original whatever formats and scales are configured, because no other original can have them.
     *
     * @return list<string>
     */
    public function reserved(string $originalPath): array
    {
        $scales = \str_contains($this->profile->variantPath, '{scale}') ? \range(1, self::MAX_SCALE) : [1];
        $paths = [];
        foreach ($this->profile->variants as $variant) {
            foreach ($scales as $scale) {
                foreach (ImageFormat::cases() as $format) {
                    $paths[] = $this->withoutExtension(self::stem($originalPath), $variant->name, $scale) . '.' . $format->extension();
                }
            }
        }

        return \array_values(\array_diff($paths, [$originalPath]));
    }

    /**
     * Originals that differ only in the extension would have the same variants.
     *
     * @return list<string>
     */
    public function siblings(string $originalPath): array
    {
        $extensions = [...\array_map(static fn (ImageFormat $format): string => $format->extension(), ImageFormat::cases()), ...ImageType::HEIF_EXTENSIONS];
        $paths = \array_map(static fn (string $extension): string => self::stem($originalPath) . '.' . $extension, $extensions);

        return \array_values(\array_diff($paths, [$originalPath], $this->reserved($originalPath)));
    }

    /**
     * True for "photo_thumb" when "photo" may be an original with the variant "thumb", and for a path whose own variant
     * could belong to such an original. Only the longer one of two paths in conflict is refused.
     */
    public function isTakenByVariant(string $originalPath): bool
    {
        $stem = self::stem($originalPath);
        $candidates = [$stem, ...\array_map(self::stem(...), $this->reserved($originalPath))];

        foreach ($this->profile->variants as $variant) {
            for ($scale = 1; $scale <= self::MAX_SCALE; ++$scale) {
                $parts = \explode("\0", $this->render("\0", $variant->name, $scale));
                $pattern = '~\A' . \implode('(.+)', \array_map(\preg_quote(...), $parts)) . '\z~';
                foreach ($candidates as $candidate) {
                    $other = 1 === \preg_match($pattern, $candidate, $matches) ? $matches[1] ?? '' : '';
                    if ($this->usesFolder()) {
                        $other .= '/' . $this->original->fixedName();
                    }
                    if (\strlen($other) < \strlen($stem) && $this->original->matches($other)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether the variant always has the path of the original, extension aside.
     */
    public function coversOriginal(string $variant): bool
    {
        return $this->withoutExtension($this->original->template, $variant, 1) === $this->original->template;
    }

    private function withoutExtension(string $stem, string $variant, int $scale): string
    {
        return $this->render($this->usesFolder() ? Path::getDirectory($stem) : $stem, $variant, $scale);
    }

    private function render(string $base, string $variant, int $scale): string
    {
        return \strtr($this->profile->variantPath, [
            '{path}' => $base,
            '{folder}' => $base,
            '{variant}' => $variant,
            '{scale}' => 1 === $scale ? '' : '@' . $scale . 'x',
        ]);
    }

    private function usesFolder(): bool
    {
        return \str_contains($this->profile->variantPath, '{folder}');
    }

    private static function stem(string $path): string
    {
        return (string) \preg_replace('~\.[^./]*\z~', '', $path);
    }
}
