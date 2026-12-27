<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture\Comment;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture\Label;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture\LogEntry;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture\Playlist;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture\Post;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture\Setting;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Every value is read back from the database, the object alone would not show that it was not saved.
 */
final class TimestampListenerTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string CREATED = '2027-03-01 08:00:00';
    private const string UPDATED = '2027-03-02 09:30:00';

    private EntityManagerInterface $entityManager;

    private Post $post;

    protected function setUp(): void
    {
        self::mockTime(self::CREATED);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $this->post = new Post();
        $this->post->labels->add($this->label());
        $this->post->suggestedLabels->add($this->label());
        $this->post->comments->add(new Comment($this->post));
        $entityManager->persist($this->post);
        $entityManager->flush();
        self::mockTime(self::UPDATED);
    }

    public function testInsertSavesOnlyTheTimeOfCreation(): void
    {
        self::assertSame([self::CREATED, null], $this->savedTimes());
    }

    /**
     * @param \Closure(Post, Label): mixed $edit
     */
    #[DataProvider('edits')]
    public function testEditSavesItsTime(\Closure $edit): void
    {
        $edit($this->post, $this->label());
        $this->entityManager->flush();

        self::assertSame([self::CREATED, self::UPDATED], $this->savedTimes());
    }

    /**
     * @return iterable<string, array{\Closure(Post, Label): mixed}>
     */
    public static function edits(): iterable
    {
        yield 'field' => [static fn (Post $post): string => $post->title = 'Another'];
        yield 'embedded object' => [static fn (Post $post): string => $post->address->city = 'Brno'];
        yield 'item added to a collection' => [static fn (Post $post, Label $label) => $post->labels->add($label)];
        yield 'item removed from a collection' => [static fn (Post $post): mixed => $post->labels->remove(0)];
        yield 'emptied collection' => [static fn (Post $post) => $post->labels->clear()];
        yield 'replaced collection' => [static fn (Post $post, Label $label): mixed => $post->labels = new ArrayCollection([$label])];
        // Doctrine deletes all rows of these two and inserts them again.
        yield 'emptied collection filled with the same items' => [static function (Post $post): void {
            $labels = $post->labels->toArray();
            $post->labels->clear();
            \array_walk($labels, $post->labels->add(...));
        }];
        yield 'collection replaced by one with the same items' => [static fn (Post $post): mixed => $post->labels = new ArrayCollection($post->labels->toArray())];
        yield 'field together with one that is not an edit' => [static function (Post $post): void {
            $post->title = 'Another';
            $post->score = 5;
        }];
        yield 'collection together with a field that is not an edit' => [static function (Post $post, Label $label): void {
            $post->labels->add($label);
            $post->score = 5;
        }];
    }

    /**
     * @param \Closure(Post, Label): mixed $change
     */
    #[DataProvider('changesThatAreNotEdits')]
    public function testOtherChangesKeepTheTime(\Closure $change, string $sql): void
    {
        $change($this->post, $this->label());
        $this->entityManager->flush();

        self::assertSame([self::CREATED, null], $this->savedTimes());
        self::assertSame(5, $this->entityManager->getConnection()->fetchOne($sql));
    }

    /**
     * @return iterable<string, array{\Closure(Post, Label): mixed, string}>
     */
    public static function changesThatAreNotEdits(): iterable
    {
        yield 'field' => [static fn (Post $post): int => $post->score = 5, 'SELECT score FROM Post'];
        yield 'embedded object' => [static fn (Post $post): int => $post->statistics->views = 5, 'SELECT statistics_views FROM Post'];
        yield 'field of an embedded object' => [static fn (Post $post): int => $post->address->checks = 5, 'SELECT address_checks FROM Post'];
        yield 'nested embedded object' => [static fn (Post $post): int => $post->address->statistics->views = 5, 'SELECT address_statistics_views FROM Post'];
        yield 'field of a nested embedded object' => [static fn (Post $post): int => $post->address->geocoding->attempts = 5, 'SELECT address_geocoding_attempts FROM Post'];
        yield 'new item of a one-to-many collection' => [static fn (Post $post) => $post->comments->add(new Comment($post)), 'SELECT COUNT(*) + 3 FROM Comment'];
        yield 'replaced one-to-many collection' => [static fn (Post $post): mixed => $post->comments = new ArrayCollection([new Comment($post)]), 'SELECT COUNT(*) + 3 FROM Comment'];
        yield 'item removed and added again' => [static function (Post $post): void {
            $label = $post->labels->first();
            \assert($label instanceof Label);
            $post->labels->removeElement($label);
            $post->labels->add($label);
        }, 'SELECT COUNT(*) + 4 FROM post_label'];
        yield 'collection' => [static fn (Post $post, Label $label) => $post->suggestedLabels->add($label), 'SELECT COUNT(*) + 3 FROM post_suggested_label'];
        yield 'emptied collection' => [static fn (Post $post) => $post->suggestedLabels->clear(), 'SELECT COUNT(*) + 5 FROM post_suggested_label'];
    }

    public function testRemovedRecordWithAnEmptiedCollectionIsDeleted(): void
    {
        $this->post->labels->clear();
        $this->entityManager->remove($this->post);
        $this->entityManager->flush();

        self::assertSame(0, $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM Post'));
    }

    public function testFlushWithoutAChangeKeepsTheTime(): void
    {
        $this->entityManager->flush();

        self::assertSame([self::CREATED, null], $this->savedTimes());
    }

    public function testRecordEditedByAnOnFlushListenerGetsTheTime(): void
    {
        $listener = new class($this->post) {
            public function __construct(private readonly Post $post)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                $this->post->title = 'Another';
                $entityManager = $args->getObjectManager();
                $entityManager->getUnitOfWork()->recomputeSingleEntityChangeSet($entityManager->getClassMetadata(Post::class), $this->post);
            }
        };
        $this->entityManager->getEventManager()->addEventListener(Events::onFlush, $listener);
        // Without any other change there is nothing to flush.
        $this->label();

        $this->entityManager->flush();

        self::assertSame('Another', $this->entityManager->getConnection()->fetchOne('SELECT title FROM Post'));
        self::assertSame([self::CREATED, self::UPDATED], $this->savedTimes());
    }

    public function testRecordWithoutATimeOfCreationGetsTheTimeOfUpdateOnInsertToo(): void
    {
        $setting = new Setting();
        $this->entityManager->persist($setting);
        $this->entityManager->flush();
        self::assertSame(self::UPDATED, $this->savedTime('SELECT updatedAt FROM Setting'));

        self::mockTime('2027-03-03 10:00:00');
        $setting->visit();
        $this->entityManager->flush();
        self::assertSame(1, $this->entityManager->getConnection()->fetchOne('SELECT visits FROM Setting'));
        self::assertSame(self::UPDATED, $this->savedTime('SELECT updatedAt FROM Setting'));

        $setting->value = 'second';
        $this->entityManager->flush();
        self::assertSame('2027-03-03 10:00:00', $this->savedTime('SELECT updatedAt FROM Setting'));
    }

    public function testRecordWithoutTheInterfacesIsLeftAlone(): void
    {
        $playlist = new Playlist();
        $this->entityManager->persist($playlist);
        $this->entityManager->flush();

        $playlist->labels->add($this->label());
        $this->entityManager->flush();
        self::assertSame(1, $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM playlist_label'));

        $playlist->labels->clear();
        $this->entityManager->flush();
        self::assertSame(0, $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM playlist_label'));
    }

    public function testRecordWithOnlyTheTimeOfCreationKeepsIt(): void
    {
        $entry = new LogEntry();
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        self::mockTime('2027-03-03 10:00:00');
        $entry->message = 'second';
        $this->entityManager->flush();

        self::assertSame('second', $this->entityManager->getConnection()->fetchOne('SELECT message FROM LogEntry'));
        self::assertSame(self::UPDATED, $this->savedTime('SELECT createdAt FROM LogEntry'));
    }

    private function label(): Label
    {
        $label = new Label();
        $this->entityManager->persist($label);

        return $label;
    }

    /**
     * @return array{string|null, string|null}
     */
    private function savedTimes(): array
    {
        return [$this->savedTime('SELECT createdAt FROM Post'), $this->savedTime('SELECT updatedAt FROM Post')];
    }

    private function savedTime(string $sql): ?string
    {
        $time = $this->entityManager->getConnection()->fetchOne($sql);
        \assert(null === $time || \is_string($time));

        return $time;
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }
}
