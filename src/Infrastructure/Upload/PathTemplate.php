<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Exception\InvalidUploadPathException;
use Pierotto\SymfonyCore\Domain\Utils\Strings;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
final readonly class PathTemplate
{
    private const string PLACEHOLDER = '\{(?:hash:(?:[1-9]|[12]\d|3[0-2])|[A-Za-z][A-Za-z0-9_]*)\}';
    private const string FOLDER = '(?:[A-Za-z0-9_-]|' . self::PLACEHOLDER . ')(?:[A-Za-z0-9._-]|' . self::PLACEHOLDER . ')*';
    private const string FILE = '(?:[A-Za-z0-9_-]|' . self::PLACEHOLDER . ')+';

    /**
     * No dot, a value such as "shell.php" would make a file that some web servers run.
     */
    private const string VALUE = '/\A[A-Za-z0-9_-]{1,100}\z/';

    private const int SLUG_LENGTH = 100;
    private const string EMPTY_SLUG = 'file';

    /** @var list<string> */
    private array $valueNames;

    public function __construct(private string $template)
    {
        \preg_match_all('/\{(\w+)\}/', $template, $matches);
        $this->valueNames = \array_values(\array_diff(\array_unique($matches[1]), ['hash', 'shard', 'slug']));
    }

    public static function isValid(string $template): bool
    {
        return 1 === \preg_match('~\A(?:' . self::FOLDER . '/)*' . self::FILE . '\z~', $template);
    }

    public function isRandom(): bool
    {
        return \str_contains($this->template, '{hash') || \str_contains($this->template, '{shard}');
    }

    /**
     * @param array<string, int|string> $values
     */
    public function render(?string $originalName, array $values): string
    {
        $this->assertValues($values);

        $hash = \bin2hex(\random_bytes(16));
        $replacements = [
            '{hash}' => $hash,
            '{shard}' => Strings::cut($hash, 2),
            '{slug}' => $this->slug($originalName ?? ''),
        ];
        foreach ($values as $name => $value) {
            $replacements['{' . $name . '}'] = (string) $value;
        }

        return (string) \preg_replace_callback(
            '/\{hash:(\d+)\}/',
            static fn (array $matches): string => Strings::cut($hash, (int) $matches[1]),
            \strtr($this->template, $replacements),
        );
    }

    /**
     * @param array<string, int|string> $values
     */
    private function assertValues(array $values): void
    {
        $names = \array_keys($values);
        if ([] !== \array_diff($names, $this->valueNames) || [] !== \array_diff($this->valueNames, $names)) {
            throw new InvalidUploadPathException(\sprintf('The path "%s" needs exactly these values: %s.', $this->template, [] === $this->valueNames ? 'none' : \implode(', ', $this->valueNames)));
        }

        foreach ($values as $name => $value) {
            if (1 !== \preg_match(self::VALUE, (string) $value)) {
                throw new InvalidUploadPathException(\sprintf('The value of "%s" must be 1 to 100 ASCII letters, digits, "-" or "_".', $name));
            }
        }
    }

    private function slug(string $originalName): string
    {
        // A slash in a name is an ordinary character, Path would drop everything before it.
        $name = Path::getFilenameWithoutExtension(\str_replace('/', '-', $originalName));
        // The second slug() removes a hyphen left at the end by the cut.
        $slug = Strings::slug(Strings::cut(Strings::slug($name), self::SLUG_LENGTH));

        return '' === $slug ? self::EMPTY_SLUG : $slug;
    }
}
