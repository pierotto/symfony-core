<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Upload;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\FileTooLargeException;
use Pierotto\SymfonyCore\Domain\Upload\UploadSource;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\UnknownProfileConsumer;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\UploadConsumer;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\UploadKernel;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class UploadsConfigurationTest extends TestCase
{
    private const string SIZE_ENV = 'SYMFONY_CORE_TEST_UPLOAD_SIZE';
    private const string PIXELS_ENV = 'SYMFONY_CORE_TEST_UPLOAD_PIXELS';
    private const string DIRECTORY_ENV = 'SYMFONY_CORE_TEST_UPLOAD_DIRECTORY';
    private const array PROFILE = ['max_size' => 7, 'mime_types' => ['text/plain'], 'directory' => '/tmp/uploads', 'path' => '{hash}'];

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
