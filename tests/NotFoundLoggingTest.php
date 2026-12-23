<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;

final class NotFoundLoggingTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $frameworkConfigs
     */
    #[DataProvider('configurations')]
    public function testLogsAnExceptionThatReachesTheKernel(array $frameworkConfigs, string $path, string $level, int $status): void
    {
        foreach ([true, false] as $isCoreBundleFirst) {
            $kernel = new NotFoundKernel($frameworkConfigs, $isCoreBundleFirst);
            $kernel->boot();
            \restore_exception_handler();
            $this->createSchema($kernel);

            $response = $kernel->handle(Request::create($path));

            $logger = $kernel->getContainer()->get('logger');
            \assert($logger instanceof RecordingLogger);
            self::assertSame([$level], $logger->exceptionLevels);
            self::assertSame($status, $response->getStatusCode());
        }
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, string, string, int}>
     */
    public static function configurations(): iterable
    {
        $base = EntityNotFoundException::class;
        $subclass = ArticleNotFoundException::class;

        yield 'bundle alone' => [[], '/article', LogLevel::INFO, 404];
        yield 'bundle alone, subclass' => [[], '/subclass', LogLevel::INFO, 404];
        yield 'application sets the level' => [[self::exceptions([$base => ['log_level' => 'error']])], '/article', LogLevel::ERROR, 404];
        yield 'application sets the status' => [[self::exceptions([$base => ['status_code' => 410]])], '/article', LogLevel::INFO, 410];
        yield 'application sets both' => [[self::exceptions([$base => ['log_level' => 'notice', 'status_code' => 410]])], '/article', LogLevel::NOTICE, 410];
        yield 'application resets the level' => [[self::exceptions([$base => ['log_level' => null]])], '/article', LogLevel::WARNING, 404];
        yield 'application sets another exception' => [[self::exceptions([\LogicException::class => ['log_level' => 'error']])], '/article', LogLevel::INFO, 404];
        yield 'application sets a parent' => [[self::exceptions([\RuntimeException::class => ['log_level' => 'error', 'status_code' => 503]])], '/article', LogLevel::INFO, 404];
        yield 'application sets a subclass' => [[self::exceptions([$subclass => ['log_level' => 'error', 'status_code' => 410]])], '/subclass', LogLevel::ERROR, 410];
        yield 'application sets the level of a subclass' => [[self::exceptions([$subclass => ['log_level' => 'error']])], '/subclass', LogLevel::ERROR, 404];
        yield 'application sets a subclass in a list' => [[['exceptions' => [['class' => $subclass, 'log_level' => 'error']]]], '/subclass', LogLevel::ERROR, 404];
        yield 'application sets a subclass in a later file' => [
            [self::exceptions([$base => ['log_level' => 'notice']]), self::exceptions([$subclass => ['status_code' => 410]])],
            '/subclass',
            LogLevel::NOTICE,
            410,
        ];
    }

    private function createSchema(NotFoundKernel $kernel): void
    {
        $registry = $kernel->getContainer()->get('doctrine');
        \assert($registry instanceof ManagerRegistry);
        $entityManager = $registry->getManager();
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
    }

    /**
     * @param array<class-string, array<string, mixed>> $exceptions
     *
     * @return array<string, mixed>
     */
    private static function exceptions(array $exceptions): array
    {
        return ['exceptions' => $exceptions];
    }
}
