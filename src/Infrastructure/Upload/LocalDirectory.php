<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Exception\FileAlreadyExistsException;
use Pierotto\SymfonyCore\Domain\Exception\FileStorageException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidUploadPathException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
final readonly class LocalDirectory
{
    private const int GROUP_ACCESS = 0o070;

    private Filesystem $filesystem;

    public function __construct(private string $directory)
    {
        $this->filesystem = new Filesystem();
    }

    /**
     * @param int $size expected size, a different one means the copy is not complete
     */
    public function create(string $path, string $sourcePath, int $size): void
    {
        $this->assertRelative($path);
        \clearstatcache(true);

        try {
            $this->createFolder($this->directory);
            $root = $this->realPath($this->directory);
            $target = Path::join($root, $path);
            $this->createFoldersInside($root, Path::getDirectory($target));
            $this->copyToNewFile($sourcePath, $target, $size);
        } catch (IOException $exception) {
            throw new FileStorageException(\sprintf('The file "%s" cannot be stored.', $path), previous: $exception);
        }
    }

    public function delete(string $path): void
    {
        $this->assertRelative($path);
        \clearstatcache(true);
        $target = $this->directory . '/' . $path;

        try {
            if (!$this->filesystem->exists($target) && !$this->isLink($target)) {
                return;
            }

            $root = $this->realPath($this->directory);
            $target = Path::join($root, $path);
            $this->assertInside($root, Path::getDirectory($target));

            // Filesystem::remove() would delete a directory with everything in it.
            if (\is_dir($target) && !$this->isLink($target)) {
                throw new InvalidUploadPathException('The path leads to a directory.');
            }

            $this->filesystem->remove($target);
        } catch (IOException $exception) {
            \clearstatcache();
            // Another process was faster, or the path is too long for any file.
            if (!\file_exists($target)) {
                return;
            }

            throw new FileStorageException(\sprintf('The file "%s" cannot be deleted.', $path), previous: $exception);
        }
    }

    /**
     * Replaces the file at once, so a reader sees either the old or the new content.
     */
    public function write(string $path, string $content): void
    {
        $this->assertRelative($path);
        \clearstatcache(true);

        try {
            $root = $this->realPath($this->directory);
            $target = Path::join($root, $path);
            $this->createFoldersInside($root, Path::getDirectory($target));

            // dumpFile() would write to the target of the symlink, wherever it is.
            if ($this->isLink($target)) {
                throw new InvalidUploadPathException('The path leads to a symlink.');
            }

            $this->filesystem->dumpFile($target, $content);
        } catch (IOException $exception) {
            throw new FileStorageException(\sprintf('The file "%s" cannot be written.', $path), previous: $exception);
        }
    }

    public function exists(string $path): bool
    {
        $this->assertRelative($path);
        \clearstatcache(true);

        try {
            return $this->filesystem->exists($this->directory . '/' . $path) || $this->isLink($this->directory . '/' . $path);
        } catch (IOException) {
            // The path is too long for any file.
            return false;
        }
    }

    /**
     * @return string|null absolute path of an existing file, null when there is none
     */
    public function locate(string $path): ?string
    {
        if (!$this->exists($path) || !\is_file($this->directory . '/' . $path)) {
            return null;
        }

        $file = $this->realPath($this->directory . '/' . $path);
        $this->assertInside($this->realPath($this->directory), $file);

        return $file;
    }

    /**
     * Filesystem::copy() and dumpFile() overwrite the target, so the file is opened and copied natively.
     */
    private function copyToNewFile(string $sourcePath, string $target, int $size): void
    {
        $source = @\fopen($sourcePath, 'r');
        if (false === $source) {
            throw new FileStorageException('The accepted file no longer exists or cannot be read.');
        }

        // PHP resolves a symlink before it opens the file, "x" would create the missing target.
        if ($this->isLink($target)) {
            throw new FileAlreadyExistsException();
        }

        // "x" is atomic, of two concurrent writers one always fails.
        $file = @\fopen($target, 'x');
        if (false === $file) {
            throw $this->filesystem->exists($target) ? new FileAlreadyExistsException() : new FileStorageException(\sprintf('The file "%s" cannot be created.', $target));
        }

        $copied = @\stream_copy_to_stream($source, $file);
        if (!\fclose($file) || $size !== $copied) {
            $this->filesystem->remove($target);

            throw new FileStorageException(\sprintf('The file "%s" cannot be written.', $target));
        }
    }

    private function assertRelative(string $path): void
    {
        $absolutePath = '/' . $path;

        if ('' === $path || \str_contains($path, "\0") || Path::canonicalize($absolutePath) !== $absolutePath) {
            throw new InvalidUploadPathException('The path must be relative and must not leave the directory.');
        }
    }

    /**
     * Compares real paths, a symlink may lead anywhere.
     */
    private function assertInside(string $root, string $folder): void
    {
        if (!Path::isBasePath($root, $this->realPath($folder))) {
            throw new InvalidUploadPathException('The path leads outside the directory.');
        }
    }

    private function realPath(string $folder): string
    {
        $realPath = $this->filesystem->readlink($folder, canonicalize: true) ?? '';

        return '' !== $realPath ? $realPath : throw new FileStorageException(\sprintf('The path "%s" does not exist.', $folder));
    }

    private function isLink(string $path): bool
    {
        return null !== $this->filesystem->readlink($path);
    }

    private function createFoldersInside(string $root, string $folder): void
    {
        if ($folder === $root) {
            return;
        }

        $this->createFoldersInside($root, Path::getDirectory($folder));
        $this->createFolder($folder);
        $this->assertInside($root, $folder);
    }

    private function createFolder(string $folder): void
    {
        if (\is_dir($folder)) {
            return;
        }

        // mkdir() would create the missing target, wherever it is.
        if ($this->isLink($folder)) {
            throw new FileStorageException(\sprintf('The symlink "%s" leads nowhere.', $folder));
        }

        // Path::getDirectory() would remove "..", which after a symlink leads to another directory.
        $this->createFolder(\dirname($folder));

        // Filesystem::mkdir() does not tell who created the directory, and only its owner may change the permissions.
        if (!@\mkdir($folder)) {
            \clearstatcache(true, $folder);
            if (\is_dir($folder)) {
                return;
            }

            throw new FileStorageException(\sprintf('The directory "%s" cannot be created.', $folder));
        }

        // Added to the current mode, so an inherited setgid bit and what umask takes from others stay.
        $this->filesystem->chmod($folder, \fileperms($folder) & 0o7777 | self::GROUP_ACCESS);
    }
}
