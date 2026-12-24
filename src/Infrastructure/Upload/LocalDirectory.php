<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Exception\FileAlreadyExistsException;
use Pierotto\SymfonyCore\Domain\Exception\FileStorageException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidUploadPathException;

/**
 * @internal
 */
final readonly class LocalDirectory
{
    private const int GROUP_ACCESS = 0o070;

    public function __construct(private string $root)
    {
    }

    /**
     * @param int $size expected size, a different one means the copy is not complete
     */
    public function create(string $path, string $sourcePath, int $size): void
    {
        $this->assertRelative($path);
        \clearstatcache();
        $target = $this->createFolders($path) . '/' . \basename($path);

        $source = @\fopen($sourcePath, 'r');
        if (false === $source) {
            throw new FileStorageException('The accepted file no longer exists or cannot be read.');
        }

        // PHP resolves a symlink before it opens the file, "x" would create the missing target.
        if (\is_link($target)) {
            throw new FileAlreadyExistsException();
        }

        // "x" is atomic, of two concurrent writers one always fails.
        $file = @\fopen($target, 'x');
        if (false === $file) {
            throw \file_exists($target) ? new FileAlreadyExistsException() : new FileStorageException(\sprintf('The file "%s" cannot be created.', $target));
        }

        $copied = @\stream_copy_to_stream($source, $file);
        if (!\fclose($file) || $size !== $copied) {
            @\unlink($target);

            throw new FileStorageException(\sprintf('The file "%s" cannot be written.', $target));
        }
    }

    public function delete(string $path): void
    {
        $this->assertRelative($path);
        \clearstatcache();
        $target = $this->root . '/' . $path;

        if (!\file_exists($target) && !\is_link($target)) {
            return;
        }

        $this->assertInside(\dirname($target));
        if (\is_dir($target) && !\is_link($target)) {
            throw new InvalidUploadPathException('The path leads to a directory.');
        }

        if (@\unlink($target)) {
            return;
        }

        \clearstatcache();
        if (\file_exists($target)) {
            throw new FileStorageException(\sprintf('The file "%s" cannot be deleted.', $target));
        }
    }

    private function assertRelative(string $path): void
    {
        if (\str_contains($path, "\0") || [] !== \array_intersect(\explode('/', $path), ['', '.', '..'])) {
            throw new InvalidUploadPathException('The path must be relative and must not leave the directory.');
        }
    }

    /**
     * Compares real paths, a symlink may lead anywhere.
     */
    private function assertInside(string $folder): void
    {
        $root = \realpath($this->root);
        $realFolder = \realpath($folder);

        if (false === $root || false === $realFolder || !\str_starts_with($realFolder . '/', $root . '/')) {
            throw new InvalidUploadPathException('The path leads outside the directory.');
        }
    }

    private function createFolders(string $path): string
    {
        $this->createFolder($this->root);

        $folder = $this->root;
        foreach (\array_slice(\explode('/', $path), 0, -1) as $name) {
            $folder .= '/' . $name;
            $this->createFolder($folder);
            $this->assertInside($folder);
        }

        return $folder;
    }

    private function createFolder(string $folder): void
    {
        if (\is_dir($folder)) {
            return;
        }

        // mkdir() would create the missing target, wherever it is.
        if (\is_link($folder)) {
            throw new FileStorageException(\sprintf('The symlink "%s" leads nowhere.', $folder));
        }

        if (!\is_dir(\dirname($folder))) {
            $this->createFolder(\dirname($folder));
        }

        if (!@\mkdir($folder)) {
            \clearstatcache(true, $folder);
            if (\is_dir($folder)) {
                return;
            }

            throw new FileStorageException(\sprintf('The directory "%s" cannot be created.', $folder));
        }

        // Added to the current mode, so an inherited setgid bit and what umask takes from others stay.
        if (!@\chmod($folder, \fileperms($folder) & 0o7777 | self::GROUP_ACCESS)) {
            throw new FileStorageException(\sprintf('The permissions of the directory "%s" cannot be set.', $folder));
        }
    }
}
