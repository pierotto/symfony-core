<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\AfterCommit\Fixture;

use Pierotto\SymfonyCore\Domain\Transaction\AfterCommitInterface;
use Pierotto\SymfonyCore\Infrastructure\Orm\AfterCommit\AfterCommitConnection;
use Pierotto\SymfonyCore\Tests\RecordingLogger;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class AfterCommitKernel extends TestKernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->extension('doctrine', ['dbal' => ['connections' => [
            'default' => ['wrapper_class' => AfterCommitConnection::class],
            'other' => ['url' => 'sqlite:///:memory:', 'wrapper_class' => AfterCommitConnection::class],
            'plain' => ['url' => 'sqlite:///:memory:'],
        ]]]);
        $container->services()->set('logger', RecordingLogger::class)->public();
        $container->services()->alias('test.after_commit', AfterCommitInterface::class)->public();
    }
}
