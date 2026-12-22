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
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Category;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\CategoryRepository;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

final class AbstractGenericRepositoryTest extends KernelTestCase
{
    private ArticleRepository $repository;

    private Article $article;

    private CategoryRepository $categories;

    private Category $category;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $this->article = new Article(new Ulid(), 'First');
        $entityManager->persist($this->article);
        $this->category = new Category(12);
        $entityManager->persist($this->category);
        $entityManager->flush();

        $repository = self::getContainer()->get(ArticleRepository::class);
        \assert($repository instanceof ArticleRepository);
        $this->repository = $repository;

        $categories = self::getContainer()->get(CategoryRepository::class);
        \assert($categories instanceof CategoryRepository);
        $this->categories = $categories;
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

    public function testFindsByIntegerIdentifier(): void
    {
        self::assertSame($this->category, $this->categories->findOne(12));
        self::assertSame($this->category, $this->categories->findOneOrNull(12));
        self::assertSame($this->category, $this->categories->findOne(StringIdValue::create('12')));
        self::assertSame($this->category, $this->categories->findOne(StringIdValue::create(12)));
    }

    #[DataProvider('unknownIntegerIdentifiers')]
    public function testUnknownIntegerIdentifierIsNotFound(int|string $id): void
    {
        self::assertNull($this->categories->findOneOrNull(\is_int($id) ? $id : StringIdValue::create($id)));
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function unknownIntegerIdentifiers(): iterable
    {
        yield 'other row' => [13];
        yield 'zero' => [0];
        yield 'text' => ['abc'];
        yield 'number with a suffix' => ['12abc'];
        yield 'number with a space' => [' 12'];
        yield 'leading zero' => ['012'];
        yield 'decimal' => ['12.0'];
        yield 'out of range' => ['99999999999999999999'];
    }

    public function testIntegerDoesNotMatchAnotherIdentifierType(): void
    {
        self::assertNull($this->repository->findOneOrNull(12));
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
