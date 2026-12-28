<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Mapping;

use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\SymfonyCore\Domain\Identity\HasIdInterface;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Mapping\Fixture\Invoice;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Mapping\Fixture\Ticket;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Mapping\Fixture\Voucher;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\UuidV7;

final class MappingTraitsTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string CREATED = '2027-03-01 08:00:00';
    private const string UPDATED = '2027-03-02 09:30:00';

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::mockTime(self::CREATED);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
    }

    /**
     * @param class-string<HasIdInterface> $class
     */
    #[DataProvider('entities')]
    public function testHasTheIdentifierOnceItIsSaved(string $class): void
    {
        $entity = new $class();
        self::assertFalse($entity->hasId());
        self::assertNull($entity->getObjectId());

        $this->entityManager->persist($entity);
        $this->entityManager->flush();
        $id = $entity->getId();
        $this->entityManager->clear();

        self::assertTrue($entity->hasId());
        self::assertSame((string) $id, $entity->getObjectId());
        $found = $this->entityManager->find($class, $id);
        self::assertInstanceOf($class, $found);
        self::assertEquals($id, $found->getId());
    }

    /**
     * @return iterable<string, array{class-string<HasIdInterface>}>
     */
    public static function entities(): iterable
    {
        yield 'integer' => [Invoice::class];
        yield 'uuid' => [Ticket::class];
        yield 'ulid' => [Voucher::class];
    }

    /**
     * @param class-string<HasIdInterface> $class
     */
    #[DataProvider('entities')]
    public function testHasNoReplacementForAMissingIdentifier(string $class): void
    {
        $this->expectException(\Error::class);

        (new $class())->getId();
    }

    public function testHasAnIntegerAfterFlushAndTheOthersAfterPersist(): void
    {
        $entities = [new Invoice(), new Ticket(), new Voucher()];
        \array_walk($entities, $this->entityManager->persist(...));
        self::assertSame([false, true, true], \array_map(static fn (HasIdInterface $entity): bool => $entity->hasId(), $entities));

        $this->entityManager->flush();
        self::assertSame([true, true, true], \array_map(static fn (HasIdInterface $entity): bool => $entity->hasId(), $entities));
    }

    public function testLosesAnIntegerWhenItIsRemoved(): void
    {
        $invoice = new Invoice();
        $this->entityManager->persist($invoice);
        $this->entityManager->flush();
        $this->entityManager->remove($invoice);
        self::assertTrue($invoice->hasId());

        $this->entityManager->flush();

        self::assertFalse($invoice->hasId());
    }

    public function testFillsInTheRequiredTime(): void
    {
        $ticket = new Ticket();
        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        self::assertSame(self::CREATED, $ticket->getCreatedAt()->format('Y-m-d H:i:s'));
    }

    public function testMakesTimeOrderedUuids(): void
    {
        $ticket = new Ticket();
        $this->entityManager->persist($ticket);

        self::assertInstanceOf(UuidV7::class, $ticket->getId());
    }

    public function testKeepsTheTimesTheListenerFillsIn(): void
    {
        $invoice = new Invoice();
        self::assertNull($invoice->getCreatedAt());
        $this->entityManager->persist($invoice);
        $this->entityManager->flush();
        self::assertSame([self::CREATED, null], $this->savedTimes($invoice));

        self::mockTime(self::UPDATED);
        $saved = $this->entityManager->find(Invoice::class, $invoice->getId());
        \assert($saved instanceof Invoice);
        $saved->note = 'Paid';
        $this->entityManager->flush();

        self::assertSame([self::CREATED, self::UPDATED], $this->savedTimes($invoice));
    }

    /**
     * A changed column means a migration in every application.
     *
     * @param class-string $class
     */
    #[DataProvider('tables')]
    public function testHasTheUsualColumns(string $class, string $sql): void
    {
        $schema = (new SchemaTool($this->entityManager))->getSchemaFromMetadata([$this->entityManager->getClassMetadata($class)]);

        self::assertSame([$sql], (new MariaDBPlatform())->getCreateTablesSQL($schema->getTables()));
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function tables(): iterable
    {
        yield 'integer' => [Invoice::class, 'CREATE TABLE Invoice (note VARCHAR(255) DEFAULT NULL, createdAt DATETIME DEFAULT NULL, id INT AUTO_INCREMENT NOT NULL, updatedAt DATETIME DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8'];
        yield 'uuid' => [Ticket::class, 'CREATE TABLE Ticket (createdAt DATETIME NOT NULL, id BINARY(16) NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8'];
        yield 'ulid' => [Voucher::class, 'CREATE TABLE Voucher (createdAt DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8'];
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    /**
     * @return list<mixed>
     */
    private function savedTimes(Invoice $invoice): array
    {
        $this->entityManager->clear();
        $saved = $this->entityManager->find(Invoice::class, $invoice->getId());
        \assert($saved instanceof Invoice);

        return [$saved->getCreatedAt()?->format('Y-m-d H:i:s'), $saved->getUpdatedAt()?->format('Y-m-d H:i:s')];
    }
}
