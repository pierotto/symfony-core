<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Infrastructure\Orm\LikePattern;

/**
 * The default escape character of `LIKE`, SQLite has none. Runs only with TEST_MARIADB_HOST, as in CI.
 */
final class MariaDbLikePatternTest extends TestCase
{
    private const array TEXTS = ['jan_novak', 'janXnovak', '100%', '100 Kč', 'C:\temp', 'C:temp', 'Hi!', 'Žluťoučký kůň'];

    private Connection $connection;

    protected function setUp(): void
    {
        $host = \getenv('TEST_MARIADB_HOST');
        if (!\is_string($host) || '' === $host) {
            self::markTestSkipped('TEST_MARIADB_HOST is not set.');
        }

        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => $host,
            'user' => 'root',
            'password' => 'test',
            'dbname' => 'test',
            'charset' => 'utf8mb4',
        ]);
        $this->connection->executeStatement('CREATE TEMPORARY TABLE searched (id INT AUTO_INCREMENT PRIMARY KEY, text VARCHAR(50)) COLLATE utf8mb4_unicode_ci');
        foreach (self::TEXTS as $text) {
            $this->connection->insert('searched', ['text' => $text]);
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('patterns')]
    public function testFindsTheTextAsItIs(string $method, string $text, array $expected): void
    {
        self::assertSame($expected, $this->find('text LIKE ?', self::pattern($method, $text, LikePattern::DEFAULT_ESCAPE)));
        self::assertSame($expected, $this->find("text LIKE ? ESCAPE '!'", self::pattern($method, $text, '!')));
    }

    /**
     * The backslash is an ordinary character in this mode and `LIKE` has no escape character.
     *
     * @param list<string> $expected
     */
    #[DataProvider('patterns')]
    public function testFindsTheTextWithoutBackslashEscapes(string $method, string $text, array $expected): void
    {
        $this->connection->executeStatement("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_BACKSLASH_ESCAPES')");

        self::assertSame($expected, $this->find("text LIKE ? ESCAPE '!'", self::pattern($method, $text, '!')));
    }

    /**
     * @return iterable<array{string, string, list<string>}>
     */
    public static function patterns(): iterable
    {
        yield ['contains', 'jan_novak', ['jan_novak']];
        yield ['contains', '_', ['jan_novak']];
        yield ['contains', '%', ['100%']];
        yield ['contains', '\\', ['C:\temp']];
        yield ['contains', '\t', ['C:\temp']];
        yield ['contains', '!', ['Hi!']];
        yield ['contains', 'KUN', ['Žluťoučký kůň']];
        yield ['contains', '', self::TEXTS];
        yield ['startsWith', 'jan_', ['jan_novak']];
        yield ['startsWith', 'novak', []];
        yield ['startsWith', '100', ['100%', '100 Kč']];
        yield ['endsWith', '_novak', ['jan_novak']];
        yield ['endsWith', '%', ['100%']];
        yield ['endsWith', 'jan', []];
        yield ['endsWith', '\temp', ['C:\temp']];
    }

    private static function pattern(string $method, string $text, string $escape): string
    {
        return match ($method) {
            'contains' => LikePattern::contains($text, $escape),
            'startsWith' => LikePattern::startsWith($text, $escape),
            default => LikePattern::endsWith($text, $escape),
        };
    }

    /**
     * @return list<mixed>
     */
    private function find(string $condition, string $pattern): array
    {
        return $this->connection->fetchFirstColumn('SELECT text FROM searched WHERE ' . $condition . ' ORDER BY id', [$pattern]);
    }
}
