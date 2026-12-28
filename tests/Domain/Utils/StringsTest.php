<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Domain\Utils;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\InvalidUtf8Exception;
use Pierotto\SymfonyCore\Domain\Utils\Strings;
use Symfony\Component\String\Slugger\AsciiSlugger;

final class StringsTest extends TestCase
{
    private const string NBSP = "\u{A0}";

    private const string NARROW_NBSP = "\u{202F}";

    private const string FAMILY = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";

    #[DataProvider('provideTrimmed')]
    public function testTrimToNullAndIsBlank(?string $text, ?string $expected): void
    {
        self::assertSame($expected, Strings::trimToNull($text));
        self::assertSame(null === $expected, Strings::isBlank($text));
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function provideTrimmed(): iterable
    {
        yield 'null' => [null, null];
        yield 'empty' => ['', null];
        yield 'ASCII whitespace' => [" \t\r\n\x0B\x0C\0", null];
        yield 'non-breaking spaces' => [self::NBSP . self::NARROW_NBSP, null];
        yield 'other Unicode whitespace' => ["\u{2003}\u{2009}\u{2028}\u{3000}\u{FEFF}", null];
        yield 'zero is a text' => ['0', '0'];
        yield 'diacritics' => [" \u{A0}Žluťoučký kůň\u{202F}\n", 'Žluťoučký kůň'];
        yield 'inside is kept' => [" a \u{A0} b ", "a \u{A0} b"];
        yield 'letter sharing a byte with the non-breaking space' => ['à', 'à'];
        yield 'emoji' => [' 😀 ', '😀'];
    }

    #[DataProvider('provideLengths')]
    public function testLengthCountsCodePoints(string $text, int $expected): void
    {
        self::assertSame($expected, Strings::length($text));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideLengths(): iterable
    {
        yield 'empty' => ['', 0];
        yield 'diacritics' => ['kůň', 3];
        yield 'decomposed diacritics' => ["c\u{30C}", 2];
        yield 'non-breaking space' => ['a' . self::NBSP . 'b', 3];
        yield 'emoji' => ['😀', 1];
        yield 'joined emoji' => [self::FAMILY, 5];
    }

    #[DataProvider('provideCuts')]
    public function testCut(string $text, int $limit, string $expected): void
    {
        self::assertSame($expected, Strings::cut($text, $limit));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function provideCuts(): iterable
    {
        yield 'empty' => ['', 5, ''];
        yield 'zero' => ['kůň', 0, ''];
        yield 'negative' => ['kůň', -1, ''];
        yield 'diacritics' => ['kůň běží', 3, 'kůň'];
        yield 'exactly at the limit' => ['kůň', 3, 'kůň'];
        yield 'whitespace is kept' => ['a' . self::NBSP . 'b', 2, 'a' . self::NBSP];
        yield 'emoji' => ['😀😀', 1, '😀'];
        yield 'joined emoji falls apart' => [self::FAMILY, 1, "\u{1F468}"];
    }

    public function testLowerAndUpper(): void
    {
        self::assertSame('', Strings::lower(''));
        self::assertSame('', Strings::upper(''));
        self::assertSame('příliš žluťoučký' . self::NBSP . 'kůň 😀', Strings::lower('PŘÍLIŠ ŽLUŤOUČKÝ' . self::NBSP . 'KŮŇ 😀'));
        self::assertSame('PŘÍLIŠ ŽLUŤOUČKÝ' . self::NBSP . 'KŮŇ 😀', Strings::upper('příliš žluťoučký' . self::NBSP . 'kůň 😀'));
        self::assertSame('STRASSE', Strings::upper('straße'));
    }

    public function testTrimLower(): void
    {
        self::assertSame('', Strings::trimLower(self::NBSP . ' '));
        self::assertSame('řeka@example.com', Strings::trimLower(self::NBSP . " ŘEKA@Example.com\n"));
    }

    #[DataProvider('provideWhitespace')]
    public function testWhitespace(string $text, string $collapsed, string $removed): void
    {
        self::assertSame($collapsed, Strings::collapseWhitespace($text));
        self::assertSame($removed, Strings::removeWhitespace($text));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideWhitespace(): iterable
    {
        yield 'empty' => ['', '', ''];
        yield 'only whitespace' => [" \n" . self::NBSP, '', ''];
        yield 'mixed' => ["  Žluťoučký \t\r\n kůň ", 'Žluťoučký kůň', 'Žluťoučkýkůň'];
        yield 'single non-breaking space' => ['1' . self::NBSP . '000', '1 000', '1000'];
        yield 'narrow non-breaking space' => ['1' . self::NARROW_NBSP . '000', '1 000', '1000'];
        yield 'joined emoji stays whole' => [self::FAMILY . '  😀', self::FAMILY . ' 😀', self::FAMILY . '😀'];
    }

    #[DataProvider('provideTruncated')]
    public function testTruncate(string $text, int $limit, string $expected): void
    {
        self::assertSame($expected, Strings::truncate($text, $limit));
        self::assertLessThanOrEqual(\max(0, $limit), \mb_strlen($expected));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function provideTruncated(): iterable
    {
        yield 'empty' => ['', 5, ''];
        yield 'empty with zero limit' => ['', 0, ''];
        yield 'exactly at the limit' => ['Žluťoučký kůň', 13, 'Žluťoučký kůň'];
        yield 'fitting text keeps its whitespace' => [' kůň ', 5, ' kůň '];
        yield 'one over the limit' => ['Žluťoučký kůň', 12, 'Žluťoučký…'];
        yield 'word and ellipsis exactly at the limit' => ['Žluťoučký kůň', 10, 'Žluťoučký…'];
        yield 'ellipsis no longer fits after the word' => ['Příliš žluťoučký kůň', 16, 'Příliš…'];
        yield 'limit right after the space' => ['Příliš žluťoučký kůň', 7, 'Příliš…'];
        yield 'first word too long' => ['Nejneobhospodařovávatelnějšímu poli', 5, 'Nejn…'];
        yield 'first word as long as the limit' => ['Příliš žluťoučký', 6, 'Příli…'];
        yield 'single word too long' => ['Nejneobhospodařovávatelnějšímu', 5, 'Nejn…'];
        yield 'only the ellipsis fits' => ['Příliš žluťoučký', 1, '…'];
        yield 'nothing fits' => ['Příliš žluťoučký', 0, ''];
        yield 'negative limit' => ['Příliš žluťoučký', -1, ''];
        yield 'new line separates words' => ["Příliš\nžluťoučký", 10, 'Příliš…'];
        yield 'non-breaking space does not separate words' => ['Cena 10' . self::NBSP . '000 Kč', 9, 'Cena…'];
        yield 'surrounding whitespace is dropped first' => ["  Příliš žluťoučký\n", 9, 'Příliš…'];
        yield 'fits without surrounding whitespace' => ["kůň\n", 3, 'kůň'];
        yield 'emoji' => ['😀😀 😀😀', 4, '😀😀…'];
    }

    public function testTruncateNeverExceedsTheLimit(): void
    {
        foreach (['a bb ccc dddd eeeee', 'aaaaaaaa b', ' a  b ', "aa\u{A0}bb cc", 'aaaaaaaaaa'] as $text) {
            for ($limit = 0; $limit <= 20; ++$limit) {
                self::assertLessThanOrEqual($limit, \mb_strlen(Strings::truncate($text, $limit)));
            }
        }
    }

    #[DataProvider('provideAscii')]
    public function testAsciiAndSlug(string $text, string $ascii, string $slug): void
    {
        self::assertSame($ascii, Strings::ascii($text));
        self::assertSame($slug, Strings::slug($text));
        self::assertSame($slug, Strings::slug($text, null));
        self::assertSame($slug, Strings::slug($text, ''));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideAscii(): iterable
    {
        yield 'empty' => ['', '', ''];
        yield 'Czech' => ['Příliš žluťoučký kůň', 'Prilis zlutoucky kun', 'prilis-zlutoucky-kun'];
        yield 'decomposed' => ["C\u{30C}esko", 'Cesko', 'cesko'];
        yield 'letters without decomposition' => ['Łódź Straße Ærø', 'Lodz Strasse AEro', 'lodz-strasse-aero'];
        yield 'German umlaut has no special rule' => ['Müller', 'Muller', 'muller'];
        yield 'punctuation' => [' „Ahoj“ – světe… ', ' ,,Ahoj" - svete... ', 'ahoj-svete'];
        yield 'non-breaking space' => ['10' . self::NBSP . '000', '10 000', '10-000'];
        yield 'emoji' => ['kůň😀běží', 'kun?bezi', 'kun-bezi'];
        yield 'euro' => ['5 €', '5 ?', '5'];
        yield 'other script' => ['Привет', '??????', ''];
        yield 'only punctuation' => ['?!', '?!', ''];
    }

    #[DataProvider('provideLocalizedSlugs')]
    public function testSlugWithLocale(string $text, string $locale, string $expected): void
    {
        self::assertSame($expected, Strings::slug($text, $locale));
        self::assertSame($expected, (new AsciiSlugger())->slug($text, '-', $locale)->lower()->toString());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideLocalizedSlugs(): iterable
    {
        $slugs = [
            'Müller & Söhne' => ['en' => 'muller-and-sohne', 'en_GB' => 'muller-and-sohne', 'de' => 'mueller-soehne', 'de_AT' => 'mueller-soehne', 'de-AT' => 'mueller-soehne', 'cs' => 'muller-sohne', 'it' => 'muller-sohne'],
            '50% & me@home' => ['en' => '50-and-me-at-home', 'de' => '50-me-home', 'de_AT' => '50-me-home', 'cs' => '50-me-home', 'it' => '50-me-home'],
            'Кафе Пушкин' => ['en' => 'kafe-pushkin', 'de' => 'kafe-pushkin', 'de_AT' => 'kafe-pushkin', 'cs' => 'kafe-pushkin', 'it' => 'kafe-pushkin', 'ru' => 'kafe-pushkin'],
            'Příliš žluťoučký kůň' => ['cs' => 'prilis-zlutoucky-kun'],
            'Perché no?' => ['it' => 'perche-no'],
            '' => ['en' => ''],
            '?!' => ['de' => ''],
        ];

        foreach ($slugs as $text => $locales) {
            foreach ($locales as $locale => $expected) {
                yield \sprintf('"%s" in %s', $text, $locale) => [$text, $locale, $expected];
            }
        }
    }

    /**
     * @param \Closure(string): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testInvalidUtf8(\Closure $call): void
    {
        $this->expectException(InvalidUtf8Exception::class);

        $call("k\xF9\xF2");
    }

    /**
     * @return iterable<string, array{\Closure(string): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'isBlank' => [Strings::isBlank(...)];
        yield 'trimToNull' => [Strings::trimToNull(...)];
        yield 'length' => [Strings::length(...)];
        yield 'cut' => [static fn (string $text): string => Strings::cut($text, 1)];
        yield 'lower' => [Strings::lower(...)];
        yield 'upper' => [Strings::upper(...)];
        yield 'trimLower' => [Strings::trimLower(...)];
        yield 'collapseWhitespace' => [Strings::collapseWhitespace(...)];
        yield 'removeWhitespace' => [Strings::removeWhitespace(...)];
        yield 'truncate' => [static fn (string $text): string => Strings::truncate($text, 10)];
        yield 'ascii' => [Strings::ascii(...)];
        yield 'slug' => [Strings::slug(...)];
        yield 'slug with a locale' => [static fn (string $text): string => Strings::slug($text, 'en')];
        yield 'slug with an empty locale' => [static fn (string $text): string => Strings::slug($text, '')];
    }
}
