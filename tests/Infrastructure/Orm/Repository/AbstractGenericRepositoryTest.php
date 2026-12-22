<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Article;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\ArticleRepository;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Category;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\CategoryRepository;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Tag;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\TagRepository;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class AbstractGenericRepositoryTest extends KernelTestCase
{
    private ArticleRepository $articles;

    private Article $article;

    private CategoryRepository $categories;

    private Category $category;

    private TagRepository $tags;

    private Tag $tag;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $this->article = new Article(new Ulid(), 'First');
        $entityManager->persist($this->article);
        $this->category = new Category(12);
        $entityManager->persist($this->category);
        $this->tag = new Tag(Uuid::v7());
        $entityManager->persist($this->tag);
        $entityManager->flush();

        $articles = self::getContainer()->get(ArticleRepository::class);
        \assert($articles instanceof ArticleRepository);
        $this->articles = $articles;

        $categories = self::getContainer()->get(CategoryRepository::class);
        \assert($categories instanceof CategoryRepository);
        $this->categories = $categories;

        $tags = self::getContainer()->get(TagRepository::class);
        \assert($tags instanceof TagRepository);
        $this->tags = $tags;
    }

    public function testFindsByUlid(): void
    {
        $id = $this->article->id->toString();

        self::assertSame($this->article, $this->articles->findOne($id));
        self::assertSame($this->article, $this->articles->findOneOrNull($id));
        self::assertSame([$this->article], $this->articles->findAll());
    }

    public function testFindsByUuid(): void
    {
        self::assertSame($this->tag, $this->tags->findOne($this->tag->id->toString()));
    }

    public function testFindsByInteger(): void
    {
        self::assertSame($this->category, $this->categories->findOne(12));
        self::assertSame($this->category, $this->categories->findOne('12'));
    }

    #[DataProvider('unknownUids')]
    public function testUnknownUidIsNotFound(int|string $id): void
    {
        self::assertNull($this->articles->findOneOrNull($id));
        self::assertNull($this->tags->findOneOrNull($id));

        $this->expectExceptionObject(new EntityNotFoundException('Entity not found.'));
        $this->articles->findOne($id);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function unknownUids(): iterable
    {
        yield 'other row' => ['01JFQZ0000000000000000000Z'];
        yield 'malformed' => ['not-a-uid'];
        yield 'empty' => [''];
        yield 'integer' => [12];
    }

    #[DataProvider('unknownIntegers')]
    public function testUnknownIntegerIsNotFound(int|string $id): void
    {
        self::assertNull($this->categories->findOneOrNull($id));
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function unknownIntegers(): iterable
    {
        yield 'other row' => [13];
        yield 'zero' => [0];
        yield 'empty' => [''];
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
