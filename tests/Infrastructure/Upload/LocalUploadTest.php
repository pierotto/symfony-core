<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Upload;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\EmptyFileException;
use Pierotto\SymfonyCore\Domain\Exception\FileAlreadyExistsException;
use Pierotto\SymfonyCore\Domain\Exception\FileStorageException;
use Pierotto\SymfonyCore\Domain\Exception\FileTooLargeException;
use Pierotto\SymfonyCore\Domain\Exception\IncompleteUploadException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidBase64Exception;
use Pierotto\SymfonyCore\Domain\Exception\InvalidUploadPathException;
use Pierotto\SymfonyCore\Domain\Exception\TooManyPixelsException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;
use Pierotto\SymfonyCore\Domain\Exception\UnsupportedFileTypeException;
use Pierotto\SymfonyCore\Domain\Exception\UploadStorageMissingException;
use Pierotto\SymfonyCore\Domain\Upload\AcceptedFile;
use Pierotto\SymfonyCore\Domain\Upload\UploadSource;
use Pierotto\SymfonyCore\Infrastructure\Upload\Base64Decoder;
use Pierotto\SymfonyCore\Infrastructure\Upload\LocalUpload;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadedFileSource;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadProfile;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class LocalUploadTest extends TestCase
{
    private const array TYPES = [
        'text/plain', 'image/jpeg', 'image/webp', 'image/heic', 'image/avif', 'image/svg+xml', 'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    private string $workspace;
    private string $directory;
    private int $umask;

    protected function setUp(): void
    {
        $this->umask = \umask();
        $this->workspace = \sys_get_temp_dir() . '/uploads_' . \bin2hex(\random_bytes(6));
        $this->directory = $this->workspace . '/media';
        \mkdir($this->workspace);
    }

    protected function tearDown(): void
    {
        \umask($this->umask);
        new Filesystem()->remove($this->workspace);
    }

    #[DataProvider('files')]
    public function testDetectsTheTypeFromTheContent(string $name, string $mimeType, string $extension): void
    {
        $file = $this->upload()->accept(UploadSource::path(__DIR__ . '/Fixture/' . $name, 'fake.exe'));

        self::assertSame($mimeType, $file->mimeType);
        self::assertSame($extension, $file->extension);
        self::assertSame(\filesize(__DIR__ . '/Fixture/' . $name), $file->size);
        self::assertSame('fake.exe', $file->originalName);
    }

    /**
     * @return iterable<array{string, string, string}>
     */
    public static function files(): iterable
    {
        yield ['image.jpg', 'image/jpeg', 'jpg'];
        yield ['image.webp', 'image/webp', 'webp'];
        yield ['photo.heic', 'image/heic', 'heic'];
        yield ['photo.avif', 'image/avif', 'avif'];
        yield ['document.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'];
    }

    public function testRefusesATypeThatIsNotAllowed(): void
    {
        try {
            $this->upload()->accept(UploadSource::path(__DIR__ . '/Fixture/reordered.docx', 'letter.docx'));
            self::fail('The file was accepted.');
        } catch (UnsupportedFileTypeException $exception) {
            self::assertSame('application/zip', $exception->mimeType);
        }
    }

    #[DataProvider('encodedContents')]
    public function testDecodesBase64(string $base64, string $content): void
    {
        $file = $this->upload(maxSize: \strlen($content))->accept(UploadSource::base64($base64));

        self::assertStringEqualsFile($file->path, $content);
        self::assertSame(\strlen($content), $file->size);
    }

    /**
     * Every content is exactly at the size limit.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function encodedContents(): iterable
    {
        yield 'no padding' => ['Zm9vYmFy', 'foobar'];
        yield 'one =' => ['Zm9vYmE=', 'fooba'];
        yield 'two =' => ['Zm9vYg==', 'foob'];
        yield 'omitted padding' => ['Zm9vYg', 'foob'];
        yield 'data URL' => ['data:image/png;base64,Zm9vYg==', 'foob'];
        yield 'data URL with parameters' => ['DATA:text/plain;charset=UTF-8;BASE64,Zm9vYg==', 'foob'];
        yield 'data URL without a type' => ['data:;base64,Zm9vYg==', 'foob'];
        yield 'whitespace' => [" Zm9\r\nvYg\t= =\n", 'foob'];

        $large = \str_repeat('0123456789', 250_000);
        yield 'several chunks' => [\base64_encode($large), $large];
        yield 'several chunks with a prefix' => ['data:text/plain;base64,' . \base64_encode($large), $large];
        yield 'several chunks in lines' => [\chunk_split(\base64_encode($large)), $large];

        $chunk = \str_repeat('abc', 262_144);
        yield 'padding just after a chunk' => [\base64_encode($chunk . 'd'), $chunk . 'd'];
        yield 'line break just after a padded chunk' => [\base64_encode(\substr($chunk, 1)) . "\n", \substr($chunk, 1)];
        yield 'padding split between chunks' => [' ' . \base64_encode(\substr($chunk, 1)), \substr($chunk, 1)];
    }

    #[DataProvider('invalidBase64')]
    public function testRefusesInvalidBase64(string $base64): void
    {
        $this->expectException(InvalidBase64Exception::class);

        $this->upload()->accept(UploadSource::base64($base64));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBase64(): iterable
    {
        yield 'other characters' => ['Zm9*YmFy'];
        yield 'URL-safe alphabet' => ['Zm9v-_Fy'];
        yield 'one character left' => ['Zm9vY'];
        yield 'data after the padding' => ['Zm9vYg==Zm9v'];
        yield 'padding only' => [\str_repeat('=', 5000)];
        yield 'data after the padding in another chunk' => [\base64_encode(\str_repeat('a', 786_431)) . 'Zm9v'];
        yield 'data URL without base64' => ['data:text/plain,hello'];
        yield 'data URL without data' => ['data:text/plain;base64'];
    }

    public function testRefusesALargeBase64BeforeDecoding(): void
    {
        $this->expectException(FileTooLargeException::class);

        // Decoding would fail on the asterisks.
        $this->upload(maxSize: 5)->accept(UploadSource::base64('********'));
    }

    public function testDecodesWithoutHoldingTheContentInMemory(): void
    {
        $base64 = \base64_encode(\str_repeat('0123456789', 2_000_000));
        \memory_reset_peak_usage();
        $before = \memory_get_usage();

        $file = Base64Decoder::decode($base64, 20_000_000);

        self::assertLessThan(4_000_000, \memory_get_peak_usage() - $before);
        self::assertSame(20_000_000, \fstat($file)['size'] ?? null);
    }

    #[DataProvider('emptySources')]
    public function testRefusesAnEmptyFile(UploadSource $source): void
    {
        $this->expectException(EmptyFileException::class);

        $this->upload()->accept($source);
    }

    /**
     * @return iterable<array{UploadSource}>
     */
    public static function emptySources(): iterable
    {
        yield [UploadSource::base64('')];
        yield [UploadSource::base64('data:image/png;base64,')];
    }

    public function testRefusesAnEmptyFileGivenByItsPath(): void
    {
        $this->expectException(EmptyFileException::class);

        $this->upload()->accept(UploadSource::path($this->file('')));
    }

    public function testChecksTheSizeOfAFile(): void
    {
        $path = $this->file('123456');

        self::assertSame(6, $this->upload(maxSize: 6)->accept(UploadSource::path($path))->size);

        $this->expectException(FileTooLargeException::class);
        $this->upload(maxSize: 5)->accept(UploadSource::path($path));
    }

    #[DataProvider('unreadablePaths')]
    public function testRefusesAPathThatIsNotAFile(string $path): void
    {
        $this->expectException(FileStorageException::class);

        $this->upload()->accept(UploadSource::path($path));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function unreadablePaths(): iterable
    {
        yield [''];
        yield ['/missing'];
        yield [__DIR__];
        yield ["/tmp/a\0b"];
        yield ['http://127.0.0.1/a.jpg'];
        yield ['data://text/plain,hello'];
        yield ['php://stdin'];
        yield ['/' . \str_repeat('a/', 3000)];
    }

    #[DataProvider('uploadErrors')]
    public function testTranslatesTheErrorOfAnUpload(int $error, string $exception): void
    {
        try {
            UploadedFileSource::from(new UploadedFile('', 'photo.jpg', null, $error));
            self::fail('The file was accepted.');
        } catch (\Throwable $e) {
            self::assertSame($exception, $e::class);
        }
    }

    /**
     * @return iterable<array{int, class-string}>
     */
    public static function uploadErrors(): iterable
    {
        yield [\UPLOAD_ERR_INI_SIZE, FileTooLargeException::class];
        yield [\UPLOAD_ERR_FORM_SIZE, FileTooLargeException::class];
        yield [\UPLOAD_ERR_PARTIAL, IncompleteUploadException::class];
        yield [\UPLOAD_ERR_NO_FILE, EmptyFileException::class];
        yield [\UPLOAD_ERR_NO_TMP_DIR, FileStorageException::class];
        yield [\UPLOAD_ERR_CANT_WRITE, FileStorageException::class];
        yield [\UPLOAD_ERR_EXTENSION, FileStorageException::class];
    }

    public function testAcceptsAnUploadedFile(): void
    {
        $uploaded = new UploadedFile($this->file('content'), "Příliš \xFF.html", 'text/html', test: true);

        $file = $this->upload()->accept(UploadedFileSource::from($uploaded));

        self::assertSame('text/plain', $file->mimeType);
        self::assertSame('txt', $file->extension);
        self::assertSame('Příliš ?.html', $file->originalName);
    }

    #[DataProvider('images')]
    public function testChecksThePixelsOfAnImage(string $content, int $width, int $height): void
    {
        $source = UploadSource::base64(\base64_encode($content));

        self::assertGreaterThan(0, $this->upload(maxPixels: $width * $height)->accept($source)->size);

        try {
            $this->upload(maxPixels: $width * $height - 1)->accept($source);
            self::fail('The image was accepted.');
        } catch (TooManyPixelsException $exception) {
            self::assertSame([$width, $height], [$exception->width, $exception->height]);
            self::assertSame($width * $height - 1, $exception->maxPixels);
        }
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function images(): iterable
    {
        yield 'jpeg' => [self::fixture('image.jpg'), 30, 20];
        yield 'webp' => [self::fixture('image.webp'), 30, 20];
        yield 'heic of 48 tiles' => [self::fixture('photo.heic'), 4032, 3024];
        yield 'avif of many tiles' => [self::fixture('photo.avif'), 4032, 3024];
        yield 'svg' => ['<svg xmlns="http://www.w3.org/2000/svg" width="30" height="20"/>', 30, 20];
    }

    #[DataProvider('unreadableImages')]
    public function testRefusesAnImageWithUnreadableDimensions(string $content): void
    {
        $source = UploadSource::base64(\base64_encode($content));

        self::assertGreaterThan(0, $this->upload()->accept($source)->size);

        $this->expectException(UnreadableImageException::class);
        $this->upload(maxPixels: \PHP_INT_MAX)->accept($source);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableImages(): iterable
    {
        $heic = self::fixture('photo.heic');
        yield 'cut jpeg' => [\substr(self::fixture('image.jpg'), 0, 30)];
        yield 'cut heic' => [\substr($heic, 0, 200)];
        yield 'heic with zero dimensions' => [(string) \preg_replace('/ispe.{12}/s', 'ispe' . \str_repeat("\0", 12), $heic)];
        yield 'heic with an endless box' => [\str_replace('ipco', "ipco\0\0\0\1free\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF", $heic)];
        yield 'heic without metadata' => [\str_replace('meta', 'free', $heic)];
        yield 'svg in millimetres' => ['<svg xmlns="http://www.w3.org/2000/svg" width="30mm" height="20mm"/>'];
        yield 'svg without dimensions' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 30 20"/>'];
    }

    public function testPixelsApplyToImagesOnly(): void
    {
        self::assertSame('text/plain', $this->upload(maxPixels: 1)->accept(UploadSource::base64('Zm9vYg=='))->mimeType);
    }

    public function testDeletesTheTemporaryFileWithTheAcceptedOne(): void
    {
        $file = $this->accept('content');
        $path = $file->path;
        $this->upload()->store($file);
        self::assertFileExists($path);

        unset($file);

        \clearstatcache();
        self::assertFileDoesNotExist($path);
    }

    public function testDeletesTheTemporaryFileOfARefusedOne(): void
    {
        $before = \glob(\sys_get_temp_dir() . '/php*');

        for ($i = 0; $i < 3; ++$i) {
            try {
                $this->upload(mimeTypes: ['image/png'])->accept(UploadSource::base64('Zm9vYg=='));
                self::fail('The file was accepted.');
            } catch (UnsupportedFileTypeException) {
            }
        }

        unset($i);
        self::assertSame($before, \glob(\sys_get_temp_dir() . '/php*'));
    }

    public function testDeletesTheTemporaryFileAfterAFatalError(): void
    {
        \exec(\escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg(__DIR__ . '/Fixture/fail_with_an_accepted_file.php') . ' 2>/dev/null', $output, $exitCode);

        self::assertSame(255, $exitCode);
        self::assertStringEndsWith(' exists', $output[0]);
        self::assertFileDoesNotExist(\substr($output[0], 0, -7));
    }

    public function testKeepsAFileGivenByItsPath(): void
    {
        $path = $this->file('content');
        $upload = $this->upload();

        $upload->store($upload->accept(UploadSource::path($path)));

        self::assertStringEqualsFile($path, 'content');
    }

    /**
     * @param array<string, int|string> $values
     */
    #[DataProvider('layouts')]
    public function testComposesThePath(string $template, ?string $originalName, array $values, string $pattern): void
    {
        $stored = $this->upload(path: $template)->store($this->accept('content', $originalName), $values);

        self::assertMatchesRegularExpression($pattern, $stored->pathWithoutExtension);
        self::assertSame($stored->pathWithoutExtension . '.txt', $stored->path);
        self::assertStringEqualsFile($this->directory . '/' . $stored->path, 'content');
        self::assertSame(['txt', 'text/plain', 7, $originalName], [$stored->extension, $stored->mimeType, $stored->size, $stored->originalName]);
    }

    /**
     * @return iterable<string, array{string, string|null, array<string, int|string>, string}>
     */
    public static function layouts(): iterable
    {
        yield 'shard' => ['a/{shard}/{hash}', null, [], '~\Aa/([0-9a-f]{2})/\1[0-9a-f]{30}\z~'];
        yield 'folder of the file' => ['{hash}/original', null, [], '~\A[0-9a-f]{32}/original\z~'];
        yield 'slug' => ['{slug}-{hash:12}', 'Žluťoučký kůň.tar.JPG', [], '~\Azlutoucky-kun-tar-[0-9a-f]{12}\z~'];
        yield 'empty slug' => ['{slug}-{hash:12}', '🎉.png', [], '~\Afile-[0-9a-f]{12}\z~'];
        yield 'no name' => ['{slug}-{hash:12}', null, [], '~\Afile-[0-9a-f]{12}\z~'];
        yield 'dangerous name' => ['{slug}', "../../etc/pass\0wd.php", [], '~\Aetc-pass-wd\z~'];
        yield 'folders with dots' => ['{slug}', 'a.b/c', [], '~\Aa\z~'];
        yield 'hidden file' => ['{slug}', '.htaccess', [], '~\Afile\z~'];
        yield 'long name' => ['{slug}', \str_repeat('a', 99) . ' ' . \str_repeat('b', 300), [], '~\Aa{99}\z~'];
        yield 'own values' => ['{ownerId}/{recordId}', null, ['ownerId' => 5, 'recordId' => '0198-Ab_c'], '~\A5/0198-Ab_c\z~'];
        yield 'text around' => ['v1.2/{ownerId}-{hash:8}_x', null, ['ownerId' => 5], '~\Av1\.2/5-[0-9a-f]{8}_x\z~'];
    }

    public function testMakesASlugOfANameThatIsNotUtf8(): void
    {
        $stored = $this->upload(path: '{slug}')->store($this->accept('content', "caf\xE9 menu.pdf"));

        self::assertSame('caf-menu.txt', $stored->path);
    }

    /**
     * @param array<string, int|string> $values
     */
    #[DataProvider('invalidValues')]
    public function testRefusesInvalidValues(array $values): void
    {
        $this->expectException(InvalidUploadPathException::class);

        $this->upload(path: '{ownerId}/{hash}')->store($this->accept('content'), $values);
    }

    /**
     * @return iterable<string, array{array<string, int|string>}>
     */
    public static function invalidValues(): iterable
    {
        yield 'missing' => [[]];
        yield 'unknown' => [['ownerId' => 1, 'owner' => 1]];
        yield 'built-in' => [['ownerId' => 1, 'hash' => 'a']];
        foreach (['', '.', '..', '../a', 'a/b', 'a\\b', "a\0", "a\n", 'a.php', 'ž', '{hash}', \str_repeat('a', 101)] as $value) {
            yield \var_export($value, true) => [['ownerId' => $value]];
        }
    }

    public function testNeverOverwritesAFile(): void
    {
        $upload = $this->upload(path: '{recordId}');
        $upload->store($this->accept('first'), ['recordId' => 1]);

        try {
            $upload->store($this->accept('second'), ['recordId' => 1]);
            self::fail('The file was stored.');
        } catch (FileAlreadyExistsException) {
            self::assertStringEqualsFile($this->directory . '/1.txt', 'first');
        }
    }

    public function testDoesNotWriteThroughADanglingSymlink(): void
    {
        \mkdir($this->directory);
        \symlink($this->workspace . '/outside', $this->directory . '/1.txt');

        try {
            $this->upload(path: '{recordId}')->store($this->accept('content'), ['recordId' => 1]);
            self::fail('The file was stored.');
        } catch (FileAlreadyExistsException) {
            self::assertFileDoesNotExist($this->workspace . '/outside');
        }
    }

    public function testTriesAnotherHashWhenThePathIsTaken(): void
    {
        $upload = $this->upload(path: '{hash:1}');
        $paths = [];

        try {
            for ($count = 0; $count <= 16; ++$count) {
                $paths[] = $upload->store($this->accept('content'))->path;
            }
            self::fail('There are only 16 paths.');
        } catch (FileAlreadyExistsException) {
            self::assertGreaterThan(5, \count($paths));
            self::assertSame($paths, \array_unique($paths));
        }
    }

    public function testOnlyOneOfConcurrentWritersStoresAFile(): void
    {
        $processes = [];
        foreach (['first', 'second', 'third', 'fourth'] as $content) {
            $process = \proc_open([\PHP_BINARY, __DIR__ . '/Fixture/store_concurrently.php', $this->directory, $content], [['pipe', 'r'], ['pipe', 'w']], $pipes);
            \assert(\is_resource($process));
            $processes[$content] = [$process, $pipes[0], $pipes[1]];
        }
        foreach ($processes as [, $input]) {
            \fwrite($input, "\n");
        }

        $stored = [];
        foreach ($processes as $content => [$process, , $output]) {
            foreach (\explode(' ', \trim((string) \stream_get_contents($output))) as $recordId) {
                if ('' !== $recordId) {
                    self::assertArrayNotHasKey($recordId, $stored);
                    $stored[$recordId] = $content;
                }
            }
            self::assertSame(0, \proc_close($process));
        }

        self::assertCount(50, $stored);
        foreach ($stored as $recordId => $content) {
            self::assertStringEqualsFile($this->directory . '/owner/' . $recordId . '.txt', $content);
        }
    }

    public function testGroupCanManageStoredFilesDespiteTheUmask(): void
    {
        \umask(0o027);

        $this->upload(path: 'a/b/{recordId}')->store($this->accept('content'), ['recordId' => 1]);

        foreach (['', '/a', '/a/b'] as $folder) {
            self::assertSame(0o770, \fileperms($this->directory . $folder) & 0o7777);
        }
        self::assertSame(0o640, \fileperms($this->directory . '/a/b/1.txt') & 0o7777);
    }

    public function testKeepsThePermissionsOfExistingFolders(): void
    {
        \mkdir($this->directory);
        \chmod($this->directory, 0o2700);

        $this->upload(path: 'a/{hash}')->store($this->accept('content'));

        self::assertSame(0o2700, \fileperms($this->directory) & 0o7777);
        self::assertSame(0o2775, \fileperms($this->directory . '/a') & 0o7777);
    }

    public function testReportsADirectoryThatCannotBeCreated(): void
    {
        \touch($this->directory);

        $this->expectException(FileStorageException::class);

        $this->upload()->store($this->accept('content'));
    }

    public function testReportsAnAcceptedFileThatDisappeared(): void
    {
        $path = $this->file('content');
        $upload = $this->upload(path: 'a');
        $file = $upload->accept(UploadSource::path($path));
        \unlink($path);

        $this->expectException(FileStorageException::class);

        $upload->store($file);
    }

    public function testLeavesNoIncompleteFile(): void
    {
        $path = $this->file('content');
        $upload = $this->upload(path: 'a');
        $file = $upload->accept(UploadSource::path($path));
        \file_put_contents($path, 'cut');

        try {
            $upload->store($file);
            self::fail('The file was stored.');
        } catch (FileStorageException) {
            self::assertFileDoesNotExist($this->directory . '/a.txt');
        }
    }

    public function testDeletesAStoredFile(): void
    {
        $upload = $this->upload();
        $stored = $upload->store($this->accept('content'));

        $upload->delete($stored->path);
        $upload->delete($stored->path);
        $upload->delete('missing/folder/file.txt');
        $upload->delete("missing \xFF.txt");
        $upload->delete(\str_repeat('a/', 3000) . 'a');

        self::assertFileDoesNotExist($this->directory . '/' . $stored->path);
    }

    #[DataProvider('dangerousPaths')]
    public function testRefusesToDeleteOutsideTheDirectory(string $path): void
    {
        \mkdir($this->directory . '/folder', recursive: true);
        \file_put_contents($this->workspace . '/outside', 'content');

        try {
            $this->upload()->delete($path);
            self::fail('The path was accepted.');
        } catch (InvalidUploadPathException) {
            self::assertFileExists($this->workspace . '/outside');
        }
    }

    /**
     * @return iterable<array{string}>
     */
    public static function dangerousPaths(): iterable
    {
        yield [''];
        yield ['.'];
        yield ['../outside'];
        yield ['folder/../../outside'];
        yield ['/outside'];
        yield ["outside\0.jpg"];
        yield ['folder'];
        yield ['folder/'];
    }

    public function testDoesNotFollowASymlinkOutOfTheDirectory(): void
    {
        \mkdir($this->directory);
        \mkdir($this->workspace . '/other');
        \file_put_contents($this->workspace . '/other/1.txt', 'content');
        \symlink($this->workspace . '/other', $this->directory . '/link');
        $upload = $this->upload(path: 'link/new/{recordId}');

        try {
            $upload->store($this->accept('content'), ['recordId' => 1]);
            self::fail('The file was stored.');
        } catch (InvalidUploadPathException) {
            self::assertDirectoryDoesNotExist($this->workspace . '/other/new');
        }

        try {
            $upload->delete('link/1.txt');
            self::fail('The file was deleted.');
        } catch (InvalidUploadPathException) {
            self::assertFileExists($this->workspace . '/other/1.txt');
        }
    }

    public function testDoesNotCreateTheTargetOfADanglingSymlink(): void
    {
        \mkdir($this->directory);
        \symlink($this->workspace . '/other', $this->directory . '/link');

        try {
            $this->upload(path: 'link/{hash}')->store($this->accept('content'));
            self::fail('The file was stored.');
        } catch (FileStorageException) {
            self::assertDirectoryDoesNotExist($this->workspace . '/other');
        }
    }

    public function testDeletesASymlinkAndNotItsTarget(): void
    {
        \mkdir($this->directory);
        \file_put_contents($this->workspace . '/outside', 'content');
        \symlink($this->workspace . '/outside', $this->directory . '/link');

        $this->upload()->delete('link');

        self::assertFalse(\is_link($this->directory . '/link'));
        self::assertFileExists($this->workspace . '/outside');
    }

    public function testTheDirectoryItselfCanBeASymlink(): void
    {
        \mkdir($this->workspace . '/shared');
        \symlink($this->workspace . '/shared', $this->directory);
        $upload = $this->upload(path: 'a/{hash}');

        $stored = $upload->store($this->accept('content'));
        self::assertFileExists($this->workspace . '/shared/' . $stored->path);

        $upload->delete($stored->path);
        self::assertFileDoesNotExist($this->workspace . '/shared/' . $stored->path);
    }

    public function testKeepsParentReferencesAfterASymlinkInTheDirectory(): void
    {
        \mkdir($this->workspace . '/releases/1', recursive: true);
        \symlink($this->workspace . '/releases/1', $this->workspace . '/current');
        $this->directory = $this->workspace . '/current/../media/files';
        $upload = $this->upload(path: 'a');

        $upload->store($this->accept('content'));
        self::assertFileExists($this->workspace . '/releases/media/files/a.txt');

        $upload->delete('a.txt');
        self::assertFileDoesNotExist($this->workspace . '/releases/media/files/a.txt');
    }

    /**
     * @param \Closure(LocalUpload, AcceptedFile): mixed $call
     */
    #[DataProvider('storageCalls')]
    public function testAProfileWithoutStorageRefusesToStoreAndDelete(\Closure $call): void
    {
        $upload = new LocalUpload(UploadProfile::fromConfig('contract', ['max_size' => '5M', 'mime_types' => self::TYPES, 'max_pixels' => null]));
        $file = $upload->accept(UploadSource::base64(\base64_encode('content')));

        try {
            $call($upload, $file);
            self::fail('The call was not refused.');
        } catch (\LogicException $exception) {
            self::assertInstanceOf(UploadStorageMissingException::class, $exception);
            self::assertSame('The upload profile "contract" only accepts files. Set "directory" and "path" in "symfony_core.uploads.contract" to store them.', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{\Closure(LocalUpload, AcceptedFile): mixed}>
     */
    public static function storageCalls(): iterable
    {
        yield 'store' => [static fn (LocalUpload $upload, AcceptedFile $file) => $upload->store($file)];
        yield 'delete' => [static fn (LocalUpload $upload) => $upload->delete('a.txt')];
    }

    private static function fixture(string $name): string
    {
        return (string) \file_get_contents(__DIR__ . '/Fixture/' . $name);
    }

    private function file(string $content): string
    {
        $path = $this->workspace . '/source';
        \file_put_contents($path, $content);

        return $path;
    }

    private function accept(string $content, ?string $originalName = null): AcceptedFile
    {
        return $this->upload()->accept(UploadSource::base64(\base64_encode($content), $originalName));
    }

    /**
     * @param list<string> $mimeTypes
     */
    private function upload(int|string $maxSize = '5M', array $mimeTypes = self::TYPES, ?int $maxPixels = null, string $path = '{hash}'): LocalUpload
    {
        return new LocalUpload(UploadProfile::fromConfig('test', [
            'max_size' => $maxSize,
            'mime_types' => $mimeTypes,
            'max_pixels' => $maxPixels,
            'directory' => $this->directory,
            'path' => $path,
        ]));
    }
}
