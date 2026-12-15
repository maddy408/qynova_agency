<?php

declare(strict_types=1);

namespace App\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/** Thin wrapper around ZipArchive - the only place backup/restore touches the zip extension directly. */
final class Zip
{
    private ?ZipArchive $zip = null;

    public function create(string $path): void
    {
        $this->zip = new ZipArchive();
        if ($this->zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Unable to create zip archive at {$path}");
        }
    }

    public function openExisting(string $path): bool
    {
        $this->zip = new ZipArchive();

        return $this->zip->open($path) === true;
    }

    public function addFile(string $localPath, string $entryName): void
    {
        $this->zip?->addFile($localPath, $entryName);
    }

    public function addString(string $contents, string $entryName): void
    {
        $this->zip?->addFromString($entryName, $contents);
    }

    public function addEmptyDir(string $entryName): void
    {
        $this->zip?->addEmptyDir($entryName);
    }

    /** Adds every file under $localDir into the zip under $entryPrefix/, or an empty dir if it doesn't exist/has no files. */
    public function addDirectory(string $localDir, string $entryPrefix): void
    {
        $localDir = rtrim($localDir, '/\\');

        if (!is_dir($localDir)) {
            $this->addEmptyDir($entryPrefix);

            return;
        }

        $hasFiles = false;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($localDir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                continue;
            }
            $hasFiles = true;
            $relative = substr($file->getPathname(), strlen($localDir) + 1);
            $this->addFile($file->getPathname(), $entryPrefix . '/' . str_replace('\\', '/', $relative));
        }

        if (!$hasFiles) {
            $this->addEmptyDir($entryPrefix);
        }
    }

    public function readEntry(string $entryName): ?string
    {
        $content = $this->zip?->getFromName($entryName);

        return $content === false || $content === null ? null : $content;
    }

    public function extractEntryTo(string $entryName, string $destinationPath): void
    {
        $content = $this->readEntry($entryName);
        if ($content === null) {
            throw new RuntimeException("Zip entry not found: {$entryName}");
        }
        file_put_contents($destinationPath, $content);
    }

    public function close(): void
    {
        $this->zip?->close();
        $this->zip = null;
    }
}
