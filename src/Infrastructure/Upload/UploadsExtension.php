<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;
use Pierotto\SymfonyCore\Domain\Upload\ImageVariantsInterface;
use Pierotto\SymfonyCore\Domain\Upload\UploadInterface;
use Pierotto\SymfonyCore\Domain\Utils\Strings;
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
    // A name of a profile may contain a dot but not a colon.
    private const string VARIANTS_SUFFIX = ':variants';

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
                        ->info('Absolute path of the directory with the stored files. Without it and "path" the profile only accepts files.')
                        ->example('%kernel.project_dir%/public/media')
                    ->end()
                    ->scalarNode('path')
                        ->info('Path in the directory without an extension. Placeholders: {hash}, {hash:12}, {shard}, {slug} and any others the application passes.')
                        ->example('avatar/{shard}/{hash}')
                    ->end()
                    ->append(self::imageNode())
                ->end()
            ->end();

        return $node;
    }

    private static function imageNode(): ArrayNodeDefinition
    {
        $node = new TreeBuilder('image')->getRootNode();
        $node
            ->info('Processes stored images and makes their variants. Files of other types are stored as they are.')
            ->canBeUnset()
            ->children()
                ->booleanNode('keep_original')
                    ->info('Stores the original untouched, with its metadata such as the GPS position.')
                    ->defaultFalse()
                ->end()
                ->enumNode('format')
                    ->info('Format of the original. Null keeps it, only HEIC becomes JPEG.')
                    ->values([null, ...\array_column(ImageFormat::cases(), 'value')])
                    ->defaultNull()
                ->end()
                ->integerNode('max_width')->info('Larger originals are shrunk.')->min(1)->defaultNull()->end()
                ->integerNode('max_height')->info('Larger originals are shrunk.')->min(1)->defaultNull()->end()
                ->arrayNode('quality')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode(ImageFormat::Jpeg->value)->min(1)->max(100)->defaultValue(85)->end()
                        ->integerNode(ImageFormat::Webp->value)->min(1)->max(100)->defaultValue(80)->end()
                        ->integerNode(ImageFormat::Avif->value)->min(1)->max(100)->defaultValue(60)->end()
                    ->end()
                ->end()
                ->scalarNode('variant_path')
                    ->info('Path of a variant without an extension. Placeholders: {path} or {folder} of the original, {variant} and {scale}, which is "@2x" for the scale 2.')
                    ->defaultValue('{path}_{variant}{scale}')
                ->end()
                ->append(self::formatsNode()->defaultValue([ImageProfile::ORIGINAL_FORMAT]))
                ->booleanNode('skip_full_size')
                    ->info('Does not make a variant that would have the dimensions of the original.')
                    ->defaultFalse()
                ->end()
                ->arrayNode('variants')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->integerNode('width')->info('Largest width.')->min(1)->defaultNull()->end()
                            ->integerNode('height')->info('Largest height.')->min(1)->defaultNull()->end()
                            ->arrayNode('scales')
                                ->info('Multiples of the dimensions for screens with a higher density, 1 by default.')
                                ->performNoDeepMerging()
                                ->integerPrototype()->min(1)->max(VariantPaths::MAX_SCALE)->end()
                            ->end()
                            ->append(self::formatsNode())
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $node;
    }

    private static function formatsNode(): ArrayNodeDefinition
    {
        $node = new TreeBuilder('formats')->getRootNode();
        $node
            ->info('Formats of the variants, "original" is the one of the original. In a variant they replace those of the profile.')
            ->performNoDeepMerging()
            ->enumPrototype()
                ->values([ImageProfile::ORIGINAL_FORMAT, ...\array_column(ImageFormat::cases(), 'value')])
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
            $profile = new Definition(UploadProfile::class, [$name, $config])->setFactory([UploadProfile::class, 'fromConfig']);
            $container->register($id, LocalUpload::class)->addArgument($profile);
            $container->registerAliasForArgument($id, UploadInterface::class, $name);

            if (isset($config['image'])) {
                $container->register($id . self::VARIANTS_SUFFIX, LocalImageVariants::class)->addArgument($profile);
                $container->registerAliasForArgument($id . self::VARIANTS_SUFFIX, ImageVariantsInterface::class, $name);
            }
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

        foreach (['mime_types', 'path', 'image'] as $option) {
            if (self::usesEnvironment($config[$option] ?? null, $container)) {
                throw new InvalidConfigurationException(\sprintf('"symfony_core.uploads.%s.%s" must not use an environment variable, it is checked when the container is built.', $name, $option));
            }
        }

        $mimeTypes = new MimeTypes();
        foreach ($config['mime_types'] as $mimeType) {
            if (!\is_string($mimeType) || [] === $mimeTypes->getExtensions($mimeType)) {
                throw UploadProfile::invalid($name, 'mime_types', $mimeType, 'a type with a known extension, such as "image/jpeg"');
            }
        }

        if (\array_key_exists('directory', $config) !== \array_key_exists('path', $config)) {
            throw new InvalidConfigurationException(\sprintf('"symfony_core.uploads.%s" needs both "directory" and "path", or neither of them when it only accepts files.', $name));
        }

        if (\array_key_exists('path', $config) && (!\is_string($config['path']) || !PathTemplate::isValid($config['path']))) {
            throw UploadProfile::invalid($name, 'path', $config['path'], 'a relative path without an extension, such as "avatar/{shard}/{hash}"');
        }

        if (isset($config['image'])) {
            if (!isset($config['path'])) {
                throw new InvalidConfigurationException(\sprintf('"symfony_core.uploads.%s.image" needs "directory" and "path", images are processed when they are stored.', $name));
            }

            if (null === $config['max_pixels']) {
                throw new InvalidConfigurationException(\sprintf('"symfony_core.uploads.%s.image" needs "max_pixels", a small file may take gigabytes of memory when it is decoded.', $name));
            }

            /** @var list<string> $types */
            $types = \array_map(Strings::lower(...), $config['mime_types']);
            ImageProfile::fromConfig($name, $config['image'])->assertFits($name, $types, new PathTemplate($config['path']));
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
