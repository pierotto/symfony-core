<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository;

use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Article;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\ArticleRepository;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Category;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\CategoryRepository;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Cover;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\CoverRepository;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Tag;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\TagRepository;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Bridge\Doctrine\Types\UlidType;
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

    public function testUnreadableRowIsNotReportedAsMissing(): void
    {
        $id = $this->insertUnreadableArticle();

        $this->expectException(ConversionException::class);
        $this->articles->findOneOrNull($id);
    }

    public function testFindOneDoesNotReportUnreadableRowAsMissing(): void
    {
        $id = $this->insertUnreadableArticle();

        $this->expectException(ConversionException::class);
        $this->articles->findOne($id);
    }

    public function testManagedEntityIsReturnedWithoutReadingItsRow(): void
    {
        $this->entityManager()->getConnection()->executeStatement("UPDATE Article SET publishedAt = 'not-a-date'");

        self::assertSame($this->article, $this->articles->findOneOrNull($this->article->id->toString()));
    }

    public function testFindsByIdentifierOfAssociation(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist(new Cover($this->article));
        $entityManager->flush();
        $entityManager->clear();

        $covers = self::getContainer()->get(CoverRepository::class);
        \assert($covers instanceof CoverRepository);

        self::assertEquals($this->article->id, $covers->findOne($this->article->id->toString())->article->id);
        self::assertNull($covers->findOneOrNull((new Ulid())->toString()));
        self::assertNull($covers->findOneOrNull('not-a-uid'));
    }

    public function testFindsByUlids(): void
    {
        $second = $this->persist(new Article(new Ulid(), 'Second'));
        $this->persist(new Article(new Ulid(), 'Third'));

        self::assertSameEntities([$this->article, $second], $this->articles->findByIds([
            $second->id->toBase32(),
            $this->article->id->toRfc4122(),
        ]));
    }

    public function testFindsByUuids(): void
    {
        $second = $this->persist(new Tag(Uuid::v7()));
        $this->persist(new Tag(Uuid::v7()));

        self::assertSameEntities([$this->tag, $second], $this->tags->findByIds([
            $second->id->toBase58(),
            $this->tag->id->toRfc4122(),
        ]));
    }

    public function testFindsByIntegers(): void
    {
        $second = $this->persist(new Category(13));
        $this->persist(new Category(14));

        self::assertSameEntities([$this->category, $second], $this->categories->findByIds([13, '12']));
    }

    public function testFindsByIdentifiersOfAssociations(): void
    {
        $cover = $this->persist(new Cover($this->article));
        $this->persist(new Cover($this->persist(new Article(new Ulid(), 'Second'))));

        $covers = self::getContainer()->get(CoverRepository::class);
        \assert($covers instanceof CoverRepository);

        self::assertSame([$cover], $covers->findByIds([$this->article->id->toString(), 'not-a-uid']));
    }

    public function testReadsRowsThatAreNotManaged(): void
    {
        $this->entityManager()->clear();

        $articles = $this->articles->findByIds([$this->article->id->toString()]);

        self::assertCount(1, $articles);
        self::assertEquals($this->article, \array_first($articles));
    }

    public function testFindByIdsSkipsUnknownAndRepeatedIdentifiers(): void
    {
        $articleId = $this->article->id->toString();
        $unknownIds = \array_column(\iterator_to_array(self::unknownUids()), 0);
        self::assertSame([$this->article], $this->articles->findByIds([...$unknownIds, $articleId, $articleId]));

        $unknownIds = \array_column(\iterator_to_array(self::unknownIntegers()), 0);
        self::assertSame([$this->category], $this->categories->findByIds([...$unknownIds, 12, 12]));
    }

    public function testFindByIdsWithoutAUsableIdentifierDoesNotQuery(): void
    {
        // Any query would fail.
        $this->entityManager()->getConnection()->executeStatement('DROP TABLE Article');

        self::assertSame([], $this->articles->findByIds([]));
        self::assertSame([], $this->articles->findByIds(['not-a-uid', 12]));
    }

    public function testFindByIdsDoesNotReportAnUnreadableRowAsMissing(): void
    {
        $id = $this->insertUnreadableArticle();

        $this->expectException(ConversionException::class);
        $this->articles->findByIds([$id]);
    }

    public function testBundleProvidesTheClock(): void
    {
        self::assertInstanceOf(SystemClock::class, self::getContainer()->get('test.clock'));
    }

    /**
     * @param list<object> $expected
     * @param array<object> $actual
     */
    private static function assertSameEntities(array $expected, array $actual): void
    {
        self::assertTrue(\array_is_list($actual));
        self::assertCount(\count($expected), $actual);
        foreach ($expected as $entity) {
            self::assertContains($entity, $actual);
        }
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function persist(object $entity): object
    {
        $this->entityManager()->persist($entity);
        $this->entityManager()->flush();

        return $entity;
    }

    private function insertUnreadableArticle(): string
    {
        $id = new Ulid();
        $this->entityManager()->getConnection()->insert(
            'Article',
            ['id' => $id, 'title' => 'Unreadable', 'publishedAt' => 'not-a-date'],
            ['id' => UlidType::NAME, 'title' => Types::STRING, 'publishedAt' => Types::STRING],
        );

        return $id->toString();
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }
}
