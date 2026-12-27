<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Scheduler;

use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Domain\Scheduler\CatchUpMissedRun;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;

/**
 * A scheduled command is known only by its name and a service by its id, so the marked ones are
 * looked up while the container is built.
 */
final readonly class MissedRunPass implements CompilerPassInterface
{
    public function __construct(private string $parameter)
    {
    }

    public function process(ContainerBuilder $container): void
    {
        if (null === $container->getParameter($this->parameter)) {
            return;
        }

        if (!$container->has('scheduler.event_listener')) {
            throw new InvalidConfigurationException(\sprintf('"%s" is set, but %s Set it to null in an environment that runs no scheduled tasks.', $this->parameter, \class_exists(PreRunEvent::class) ? 'the scheduler or the messenger is not enabled in "framework".' : 'the scheduler is not installed. Run "composer require symfony/scheduler".'));
        }

        $commands = [];
        foreach ($this->markedServices($container, 'console.command') as $id => $class) {
            /** @var list<array{command?: string|null, method?: string|null}> $tags */
            $tags = $container->getDefinition($id)->getTag('console.command');
            $commands = [...$commands, ...$this->commandNames($class, $tags)];
        }

        $container->register(MissedRunListener::class, MissedRunListener::class)
            ->setArguments([
                new Reference(ClockInterface::class),
                new Reference('logger'),
                '%' . $this->parameter . '%',
                $commands,
                \array_keys($this->markedServices($container, 'scheduler.task')),
                new Reference('messenger.receiver_locator'),
            ])
            // Before the listener of Symfony, which dispatches PreRunEvent.
            ->addTag('kernel.event_listener', ['event' => WorkerMessageReceivedEvent::class, 'method' => 'onMessageReceived', 'priority' => 8])
            ->addTag('kernel.event_listener', ['event' => PreRunEvent::class, 'method' => 'onPreRun']);
    }

    /**
     * @return array<string, \ReflectionClass<object>>
     */
    private function markedServices(ContainerBuilder $container, string $tag): array
    {
        $services = [];
        foreach (\array_keys($container->findTaggedServiceIds($tag)) as $id) {
            $class = $container->getReflectionClass($container->getDefinition($id)->getClass(), false);
            if (null !== $class && [] !== $class->getAttributes(CatchUpMissedRun::class)) {
                $services[$id] = $class;
            }
        }

        return $services;
    }

    /**
     * Names with aliases are "name|alias", those of a hidden command start with "|". The name of
     * a command on a method follows the one of its class: "class:method".
     *
     * @param \ReflectionClass<object> $class
     * @param list<array{command?: string|null, method?: string|null}> $tags
     *
     * @return list<string>
     */
    private function commandNames(\ReflectionClass $class, array $tags): array
    {
        $classNames = $this->splitNames($this->attributeName($class));
        $names = [];
        foreach ($tags as $tag) {
            $method = $tag['method'] ?? null;
            if (null === $method) {
                $names = [...$names, ...$this->splitNames($tag['command'] ?? null), ...$classNames];

                continue;
            }

            $prefix = [] === $classNames ? '' : $classNames[0] . ':';
            foreach ($this->splitNames($tag['command'] ?? $this->attributeName($class->getMethod($method))) as $name) {
                $names[] = $prefix . $name;
            }
        }

        return \array_values(\array_unique($names));
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionMethod $reflection
     */
    private function attributeName(\ReflectionClass|\ReflectionMethod $reflection): ?string
    {
        return \array_first($reflection->getAttributes(AsCommand::class))?->newInstance()->name;
    }

    /**
     * @return list<string>
     */
    private function splitNames(?string $names): array
    {
        return \array_values(\array_filter(\explode('|', $names ?? ''), static fn (string $name): bool => '' !== $name));
    }
}
