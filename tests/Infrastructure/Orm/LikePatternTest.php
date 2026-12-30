<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\SymfonyCore\Infrastructure\Orm\LikePattern;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Article;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

final class LikePatternTest extends KernelTestCase
{
    public function testWritesWildcardsLiterally(): void
    {
        self::assertSame('%50\% \_ \\\\ !%', LikePattern::contains('50% _ \\ !'));
        self::assertSame('50\%%', LikePattern::startsWith('50%'));
        self::assertSame('%50\%', LikePattern::endsWith('50%'));
    }

    public function testUsesAnotherEscapeCharacter(): void
    {
        self::assertSame('%50!% !_ \\ !!%', LikePattern::contains('50% _ \\ !', '!'));
        self::assertSame('50!%%', LikePattern::startsWith('50%', '!'));
        self::assertSame('%50!%', LikePattern::endsWith('50%', '!'));
    }

    #[DataProvider('unusableEscapes')]
    public function testRefusesAnUnusableEscapeCharacter(string $escape): void
    {
        $this->expectException(\InvalidArgumentException::class);

        LikePattern::contains('text', $escape);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function unusableEscapes(): iterable
    {
        yield [''];
        yield ['%'];
        yield ['_'];
        yield ['!!'];
    }

    public function testWorksInDql(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        new SchemaTool($entityManager)->createSchema([$entityManager->getClassMetadata(Article::class)]);
        $entityManager->persist(new Article(new Ulid(), 'jan_novak!'));
        $entityManager->persist(new Article(new Ulid(), 'janXnovak!'));
        $entityManager->flush();

        $titles = $entityManager
            ->createQuery('SELECT a.title FROM ' . Article::class . " a WHERE a.title LIKE :pattern ESCAPE '!'")
            ->setParameter('pattern', LikePattern::contains('_novak!', '!'))
            ->getSingleColumnResult();

        self::assertSame(['jan_novak!'], $titles);
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }
}
