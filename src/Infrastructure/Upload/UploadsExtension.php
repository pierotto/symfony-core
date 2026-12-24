<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Upload\UploadInterface;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Mime\MimeTypes;

/**
 * @internal
 *
 * @phpstan-import-type ProfileConfig from UploadProfile
 */
final readonly class UploadsExtension
{
    private const string SERVICE_PREFIX = 'symfony_core.uploads.';

    public static function node(): ArrayNodeDefinition
    {
        $node = new TreeBuilder('uploads')->getRootNode();
        $node
            ->info('Profiles of uploaded files. Each one is a service, autowired with #[Target(\'name\')].')
            ->normalizeKeys(false)
            ->useAttributeAsKey('name')
            ->arrayPrototype()
                ->children()
                    ->scalarNode('max_size')
                        ->info('Bytes, or a number with K, M or G, which are powers of 1024 as in php.ini.')
                        ->example('5M')
                        ->isRequired()
                    ->end()
                    ->arrayNode('mime_types')
                        ->info('Allowed types as detected from the content. The extension is derived from them.')
                        ->example(['image/jpeg', 'image/png'])
                        ->isRequired()
                        ->requiresAtLeastOneElement()
                        ->performNoDeepMerging()
                        ->scalarPrototype()->end()
                    ->end()
                    ->scalarNode('max_pixels')
                        ->info('Largest width times height of an image. Null does not check it.')
                        ->example('40000000')
                        ->defaultNull()
                    ->end()
                    ->scalarNode('directory')
                        ->info('Absolute path of the directory with the stored files.')
                        ->example('%kernel.project_dir%/public/media')
                        ->isRequired()
                    ->end()
                    ->scalarNode('path')
                        ->info('Path in the directory without an extension. Placeholders: {hash}, {hash:12}, {shard}, {slug} and any others the application passes.')
                        ->example('avatar/{shard}/{hash}')
                        ->isRequired()
                    ->end()
                ->end()
            ->end();

        return $node;
    }

    /**
     * @param array<string, ProfileConfig> $profiles
     */
    public static function register(array $profiles, ContainerBuilder $container): void
    {
        if ([] === $profiles) {
            return;
        }

        if (!\class_exists(MimeTypes::class)) {
            throw new InvalidConfigurationException('"symfony_core.uploads" is set, but symfony/mime is not installed. Run "composer require symfony/mime".');
        }

        foreach ($profiles as $name => $config) {
            self::assertValid($name, $config, $container);

            $id = self::SERVICE_PREFIX . $name;
            $container->register($id, LocalUpload::class)->addArgument(
                new Definition(UploadProfile::class, [$name, $config])->setFactory([UploadProfile::class, 'fromConfig']),
            );
            $container->registerAliasForArgument($id, UploadInterface::class, $name);
        }
    }

    /**
     * @param ProfileConfig $config
     */
    private static function assertValid(string $name, array $config, ContainerBuilder $container): void
    {
        if (1 !== \preg_match('/\A[A-Za-z][A-Za-z0-9_.-]*\z/', $name)) {
            throw new InvalidConfigurationException(\sprintf('The name "%s" in "symfony_core.uploads" must start with a letter and contain only ASCII letters, digits, "_", "-" and ".".', $name));
        }

        foreach (['mime_types', 'path'] as $option) {
            if (self::usesEnvironment($config[$option], $container)) {
                throw new InvalidConfigurationException(\sprintf('"symfony_core.uploads.%s.%s" must not use an environment variable, it is checked when the container is built.', $name, $option));
            }
        }

        $mimeTypes = new MimeTypes();
        foreach ($config['mime_types'] as $mimeType) {
            if (!\is_string($mimeType) || [] === $mimeTypes->getExtensions($mimeType)) {
                throw UploadProfile::invalid($name, 'mime_types', $mimeType, 'a type with a known extension, such as "image/jpeg"');
            }
        }

        if (!\is_string($config['path']) || !PathTemplate::isValid($config['path'])) {
            throw UploadProfile::invalid($name, 'path', $config['path'], 'a relative path without an extension, such as "avatar/{shard}/{hash}"');
        }

        // Values from the environment are not known until the kernel boots.
        if (!self::usesEnvironment($config, $container)) {
            UploadProfile::fromConfig($name, $config);
        }
    }

    private static function usesEnvironment(mixed $value, ContainerBuilder $container): bool
    {
        $usedEnvs = [];
        $container->resolveEnvPlaceholders($value, null, $usedEnvs);

        return [] !== $usedEnvs;
    }
}
