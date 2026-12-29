<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Upload;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\FileTooLargeException;
use Pierotto\SymfonyCore\Domain\Exception\UploadStorageMissingException;
use Pierotto\SymfonyCore\Domain\Upload\UploadSource;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadProfile;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadsExtension;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\UnknownProfileConsumer;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\UploadConsumer;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\UploadKernel;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\VariantsConsumer;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @phpstan-import-type ProfileConfig from UploadProfile
 */
final class UploadsConfigurationTest extends TestCase
{
    private const string SIZE_ENV = 'SYMFONY_CORE_TEST_UPLOAD_SIZE';
    private const string PIXELS_ENV = 'SYMFONY_CORE_TEST_UPLOAD_PIXELS';
    private const string DIRECTORY_ENV = 'SYMFONY_CORE_TEST_UPLOAD_DIRECTORY';
    private const array PROFILE = ['max_size' => 7, 'mime_types' => ['text/plain'], 'directory' => '/tmp/uploads', 'path' => '{hash}'];

    private const array IMAGE_PROFILE = ['max_size' => '1M', 'mime_types' => ['image/jpeg', 'image/png'], 'max_pixels' => 1000, 'directory' => '/tmp/uploads', 'path' => '{hash}'];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/uploads_' . \bin2hex(\random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        unset($_ENV[self::SIZE_ENV], $_ENV[self::PIXELS_ENV], $_ENV[self::DIRECTORY_ENV]);
    }

    public function testEveryProfileIsInjectedByItsName(): void
    {
        $consumer = $this->consumer([
            'avatar' => [...self::PROFILE, 'directory' => $this->directory, 'path' => 'avatar/{hash}'],
            'product-photo' => [...self::PROFILE, 'directory' => $this->directory, 'path' => 'photo/{hash}'],
        ]);

        $source = UploadSource::base64(\base64_encode('content'));
        $avatar = $consumer->avatarUpload->store($consumer->avatarUpload->accept($source));
        $photo = $consumer->photoUpload->store($consumer->photoUpload->accept($source));

        self::assertStringStartsWith('avatar/', $avatar->path);
        self::assertStringStartsWith('photo/', $photo->path);
        self::assertFileExists($this->directory . '/' . $photo->path);
    }

    public function testAnUnknownNameStopsTheBuild(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Target('avatr')");

        $this->boot(['uploads' => ['avatar' => self::PROFILE]], UnknownProfileConsumer::class);
    }

    public function testReadsTheEnvironmentVariablesWhenItBoots(): void
    {
        $_ENV[self::PIXELS_ENV] = '100';
        $profile = [
            ...self::PROFILE,
            'max_size' => '%env(' . self::SIZE_ENV . ')%',
            'max_pixels' => '%env(int:' . self::PIXELS_ENV . ')%',
            'directory' => '%env(' . self::DIRECTORY_ENV . ')%/media',
        ];
        $accepted = UploadSource::base64(\base64_encode('content'));
        $refused = UploadSource::base64(\base64_encode(\str_repeat('x', 1025)));

        foreach (['first' => '1K', 'second' => '2K'] as $folder => $size) {
            $_ENV[self::SIZE_ENV] = $size;
            $directory = $this->directory . '/' . $folder;
            $_ENV[self::DIRECTORY_ENV] = $directory;
            $upload = $this->consumer(['avatar' => $profile, 'product-photo' => self::PROFILE])->avatarUpload;

            self::assertFileExists($directory . '/media/' . $upload->store($upload->accept($accepted))->path);
            if ('2K' === $size) {
                self::assertSame(1025, $upload->accept($refused)->size);
            } else {
                $this->assertTooLarge(1024, static fn () => $upload->accept($refused));
            }
        }
    }

    #[DataProvider('invalidEnvironmentVariables')]
    public function testRefusesAnInvalidValueFromTheEnvironment(string $option, string $value): void
    {
        $_ENV[self::SIZE_ENV] = $value;

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('symfony_core.uploads.avatar.' . $option);

        $this->boot(['uploads' => ['avatar' => [...self::PROFILE, $option => '%env(' . self::SIZE_ENV . ')%']]]);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function invalidEnvironmentVariables(): iterable
    {
        yield ['max_size', ''];
        yield ['max_size', '0'];
        yield ['max_size', '5 MB'];
        yield ['max_pixels', ''];
        yield ['max_pixels', '1.5'];
        yield ['directory', ''];
        yield ['directory', 'public/media'];
    }

    #[DataProvider('invalidOptions')]
    public function testRefusesInvalidConfiguration(string $option, mixed $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/symfony_core\.uploads\.avatar"?\.?.*' . $option . '/');

        $this->boot(['uploads' => ['avatar' => [...self::PROFILE, $option => $value]]]);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidOptions(): iterable
    {
        foreach ([null, 0, -1, 1.5, true, '', '5MB', '5Mi', 'M', '-5M', '9999999999G', '99999999999999999999'] as $size) {
            yield 'max_size ' . \var_export($size, true) => ['max_size', $size];
        }
        foreach ([0, -1, 1.5, true, '40M'] as $pixels) {
            yield 'max_pixels ' . \var_export($pixels, true) => ['max_pixels', $pixels];
        }
        foreach ([null, '', '/', 'public/media', 'file:///tmp', "/tmp/\0"] as $directory) {
            yield 'directory ' . \var_export($directory, true) => ['directory', $directory];
        }
        foreach ([null, '', '/a', 'a/', 'a//b', '../a', 'a/../b', './a', '{hash}.jpg', '{hash', '{hash:0}', '{hash:33}', '{slug:5}', '{}', '{a-b}', 'a b', "a\n", '%env(' . self::SIZE_ENV . ')%'] as $path) {
            yield 'path ' . \var_export($path, true) => ['path', $path];
        }
        yield 'image with an environment variable' => ['image', ['variant_path' => '%env(' . self::SIZE_ENV . ')%']];
        foreach ([[], ['image/*'], ['jpg'], [null], ['image/unknown'], ['%env(' . self::SIZE_ENV . ')%']] as $mimeTypes) {
            yield 'mime_types ' . \var_export($mimeTypes, true) => ['mime_types', $mimeTypes];
        }
    }

    #[DataProvider('requiredOptions')]
    public function testRefusesAMissingOption(string $option): void
    {
        $profile = self::PROFILE;
        unset($profile[$option]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($option);

        $this->boot(['uploads' => ['avatar' => $profile]]);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function requiredOptions(): iterable
    {
        yield ['max_size'];
        yield ['mime_types'];
        yield ['directory'];
        yield ['path'];
    }

    public function testAProfileWithoutStorageOnlyAcceptsFiles(): void
    {
        $_ENV[self::SIZE_ENV] = '7';
        $profile = ['max_size' => '%env(' . self::SIZE_ENV . ')%', 'mime_types' => ['text/plain']];
        $upload = $this->consumer(['avatar' => $profile, 'product-photo' => self::PROFILE])->avatarUpload;

        $file = $upload->accept(UploadSource::base64(\base64_encode('content')));
        self::assertStringEqualsFile($file->path, 'content');
        $this->assertTooLarge(7, static fn () => $upload->accept(UploadSource::base64(\base64_encode('contents'))));

        $this->expectException(UploadStorageMissingException::class);
        $this->expectExceptionMessage('"avatar"');
        $upload->store($file);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('incompleteStorages')]
    public function testRefusesAnIncompleteStorage(string $message, array $options): void
    {
        foreach (['1M', '%env(' . self::SIZE_ENV . ')%'] as $maxSize) {
            try {
                self::register(['max_size' => $maxSize, 'mime_types' => ['image/jpeg'], 'max_pixels' => 1000, ...$options]);
                self::fail(\sprintf('The configuration with the size %s was accepted.', $maxSize));
            } catch (InvalidConfigurationException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function incompleteStorages(): iterable
    {
        $pair = 'uploads.avatar" needs both "directory" and "path"';
        yield 'only a directory' => [$pair, ['directory' => '/tmp/uploads']];
        yield 'only a directory from the environment' => [$pair, ['directory' => '%env(' . self::DIRECTORY_ENV . ')%']];
        yield 'only a path' => [$pair, ['path' => '{hash}']];
        yield 'only a null directory' => [$pair, ['directory' => null]];
        yield 'both null' => ['uploads.avatar.path" is not', ['directory' => null, 'path' => null]];
        yield 'an image' => ['uploads.avatar.image" needs "directory" and "path"', ['image' => []]];
    }

    #[DataProvider('invalidNames')]
    public function testRefusesAnInvalidName(string $name): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('symfony_core.uploads');

        $this->boot(['uploads' => [$name => self::PROFILE]]);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function invalidNames(): iterable
    {
        yield ['1st'];
        yield ['my photo'];
    }

    public function testVariantsHaveTheSameTargetAsTheUpload(): void
    {
        $profile = [
            ...self::IMAGE_PROFILE,
            'directory' => $this->directory,
            'image' => ['variants' => ['small' => ['width' => 10]]],
        ];
        $consumer = $this->boot(['uploads' => ['avatar' => $profile, 'product-photo' => self::PROFILE]], VariantsConsumer::class)->getContainer()->get(VariantsConsumer::class);
        \assert($consumer instanceof VariantsConsumer);

        $file = $consumer->avatarUpload->accept(UploadSource::path(__DIR__ . '/Fixture/image.jpg'));
        $path = $consumer->avatarUpload->store($file)->path;
        $consumer->avatarVariants->make($path);

        $variants = $consumer->avatarVariants->find($path)->variants ?? [];
        self::assertCount(1, $variants);
        self::assertSame(['small', 1, 10], [$variants[0]->name, $variants[0]->scale, $variants[0]->width]);
    }

    /**
     * @param array<string, mixed> $image
     * @param array<string, mixed> $options
     */
    #[DataProvider('invalidImages')]
    public function testRefusesInvalidConfigurationOfImages(string $message, array $image, array $options = []): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        self::register([...self::IMAGE_PROFILE, 'image' => $image, ...$options]);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2?: array<string, mixed>}>
     */
    public static function invalidImages(): iterable
    {
        yield 'unknown option' => ['Unrecognized option "driver"', ['driver' => 'imagick']];
        yield 'unknown format' => ['avatar.image.format', ['format' => 'gif']];
        yield 'unknown format of variants' => ['avatar.image.formats', ['formats' => ['jpg']]];
        yield 'quality over 100' => ['avatar.image.quality.jpeg', ['quality' => ['jpeg' => 101]]];
        yield 'quality of a lossless format' => ['"png"', ['quality' => ['png' => 80]]];
        yield 'zero width' => ['avatar.image.variants.a.width', ['variants' => ['a' => ['width' => 0]]]];
        yield 'zero scale' => ['avatar.image.variants.a.scales', ['variants' => ['a' => ['width' => 5, 'scales' => [0]]]]];

        yield 'no limit of pixels' => ['needs "max_pixels"', [], ['max_pixels' => null]];
        yield 'no image among the types' => ['needs at least one type of image', [], ['mime_types' => ['application/pdf']]];
        yield 'an image that is not processed' => ['cannot process image/gif', [], ['mime_types' => ['image/jpeg', 'image/gif']]];
        yield 'a changed original that is kept' => ['image.keep_original" cannot be combined', ['keep_original' => true, 'max_width' => 100]];

        foreach (['', '{variant}', '{path}', '{path}{folder}{variant}', '{variant}/{path}', '/{path}_{variant}', '../{path}_{variant}', '{path}_{variant}.jpg/', '{path}_{variant}_{hash}', '{path}_{variant}{variant}'] as $template) {
            yield 'variant_path ' . $template => ['image.variant_path" must be', ['variant_path' => $template]];
        }
        yield 'a folder shared by originals' => ['may use {folder} only', ['variant_path' => '{folder}/{variant}'], ['path' => '{ownerId}/{hash}']];
        yield 'invalid name' => ['must have a name of ASCII', ['variants' => ['a b' => ['width' => 5]]]];
        yield 'scales without a placeholder' => ['need {scale}', ['variant_path' => '{path}_{variant}', 'variants' => ['a' => ['width' => 5, 'scales' => [1, 2]]]]];
        yield 'scales without dimensions' => ['need "width" or "height"', ['variants' => ['a' => ['scales' => [2]]]]];
        yield 'a variant that is always skipped' => ['would always skip it', ['skip_full_size' => true, 'variants' => ['a' => []]]];

        $folder = ['variant_path' => '{folder}/{variant}', 'variants' => ['original' => ['width' => 5]]];
        yield 'the path of the original' => ['same path as the original', $folder, ['path' => '{hash}/original']];
        yield 'the path of some originals' => ['same path as the original', [...$folder, 'formats' => ['jpeg']], ['path' => '{hash}/original']];
        yield 'the path of a kept original' => ['same path as the original', [...$folder, 'formats' => ['jpeg'], 'keep_original' => true], ['path' => '{hash}/original']];
    }

    public function testAVariantMayBeNamedLikeAnOriginalInAnotherFormat(): void
    {
        $image = ['format' => 'jpeg', 'variant_path' => '{folder}/{variant}', 'formats' => ['webp'], 'variants' => ['original' => []]];

        $container = $this->boot(['uploads' => ['avatar' => [...self::IMAGE_PROFILE, 'path' => '{hash}/original', 'image' => $image]]])->getContainer();

        self::assertTrue($container->hasParameter('symfony_core.uploads'));
    }

    public function testRegistersNothingWithoutProfiles(): void
    {
        $container = $this->boot([])->getContainer();

        self::assertSame([], $container->getParameter('symfony_core.uploads'));
    }

    public function testNeedsSymfonyMimeOnlyWithAProfile(): void
    {
        self::assertStringContainsString('composer require symfony/mime', $this->bootWithoutMime('configured'));
        self::assertSame('booted', $this->bootWithoutMime());
    }

    /**
     * Building a whole kernel for each invalid configuration would take a minute.
     *
     * @param array<string, mixed> $profile
     */
    private static function register(array $profile): void
    {
        /** @var array<string, ProfileConfig> $config */
        $config = new Processor()->process(UploadsExtension::node()->getNode(true), [['avatar' => $profile]]);
        UploadsExtension::register($config, new ContainerBuilder());
    }

    private function bootWithoutMime(string ...$arguments): string
    {
        $command = [\PHP_BINARY, __DIR__ . '/Fixture/boot_without_mime.php', ...$arguments];
        \exec(\implode(' ', \array_map(\escapeshellarg(...), $command)) . ' 2>&1', $output);

        return \implode("\n", $output);
    }

    private function assertTooLarge(int $maxBytes, \Closure $accept): void
    {
        try {
            $accept();
            self::fail('The file was accepted.');
        } catch (FileTooLargeException $exception) {
            self::assertSame($maxBytes, $exception->maxBytes);
        }
    }

    /**
     * @param array<string, mixed> $profiles
     */
    private function consumer(array $profiles): UploadConsumer
    {
        $consumer = $this->boot(['uploads' => $profiles], UploadConsumer::class)->getContainer()->get(UploadConsumer::class);
        \assert($consumer instanceof UploadConsumer);

        return $consumer;
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string|null $consumer
     */
    private function boot(array $config, ?string $consumer = null): UploadKernel
    {
        $kernel = new UploadKernel($config, $consumer);
        $kernel->boot();
        // FrameworkBundle registers its handler only when the boot gets that far.
        \restore_exception_handler();

        return $kernel;
    }
}
