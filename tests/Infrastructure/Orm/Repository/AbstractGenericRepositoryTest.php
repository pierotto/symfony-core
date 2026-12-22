<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Domain\ValueObject\StringIdValue;
use Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Article;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\ArticleRepository;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

final class AbstractGenericRepositoryTest extends KernelTestCase
{
    private ArticleRepository $repository;

    private Article $article;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $this->article = new Article(new Ulid(), 'First');
        $entityManager->persist($this->article);
        $entityManager->flush();

        $repository = self::getContainer()->get(ArticleRepository::class);
        \assert($repository instanceof ArticleRepository);
        $this->repository = $repository;
    }

    public function testFindsByIdentifier(): void
    {
        $id = StringIdValue::create($this->article->id->toString());

        self::assertSame($this->article, $this->repository->findOne($id));
        self::assertSame($this->article, $this->repository->findOneOrNull($id));
        self::assertSame([$this->article], $this->repository->findAll());
    }

    #[DataProvider('unknownIdentifiers')]
    public function testUnknownIdentifierIsNotFound(int|string|null $id): void
    {
        self::assertNull($this->repository->findOneOrNull(StringIdValue::create($id)));

        $this->expectExceptionObject(new EntityNotFoundException('Entity not found.'));
        $this->repository->findOne(StringIdValue::create($id));
    }

    /**
     * @return iterable<string, array{int|string|null}>
     */
    public static function unknownIdentifiers(): iterable
    {
        yield 'other row' => ['01JFQZ0000000000000000000Z'];
        yield 'malformed' => ['not-an-ulid'];
        yield 'empty' => [''];
        yield 'null' => [null];
        yield 'zero' => [0];
        yield 'zero as text' => ['0'];
    }

    public function testBundleProvidesTheClock(): void
    {
        self::assertInstanceOf(SystemClock::class, self::getContainer()->get('test.clock'));
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }
}
