<?php

namespace Skrynya\Laravel\BackupRestore\Archive;

use Closure;
use RuntimeException;
use Skrynya\Laravel\BackupRestore\Exceptions\UnableToFinalizeTemporaryZipFileException;
use Skrynya\Laravel\BackupRestore\Exceptions\UnableToOpenTemporaryZipFileException;
use Throwable;
use ZipArchive;

final class ZipArchiveBuilder
{
    /**
     * Build a temporary ZIP in an existing, caller-controlled private directory.
     * The callback owns entry names, content, checksums, and protection policy;
     * it adds entries but must not close the archive or publish it.
     * Files added via addFile() must remain readable until build() finishes.
     * After success the caller owns the returned temporary file.
     *
     * @param  Closure(ZipArchive):void  $populate
     */
    public function build(string $privateDirectory, Closure $populate): string
    {
        $directory = realpath($privateDirectory);
        if ($directory === false || ! is_dir($directory)) {
            throw new RuntimeException('Backup staging directory does not exist.');
        }

        $path = @tempnam($directory, 'backup-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary ZIP file.');
        }
        if (dirname($path) !== $directory) {
            @unlink($path);

            throw new RuntimeException('Unable to create the ZIP in the backup staging directory.');
        }

        $zip = new ZipArchive;
        $open = false;
        $complete = false;

        try {
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new UnableToOpenTemporaryZipFileException('Unable to open the temporary ZIP file.');
            }
            $open = true;

            $populate($zip);
            if (! $zip->close()) {
                throw new UnableToFinalizeTemporaryZipFileException('Unable to finalize the temporary ZIP file.');
            }
            $open = false;

            clearstatcache(true, $path);
            $size = is_file($path) ? filesize($path) : false;
            if ($size === false || $size <= 0) {
                throw new RuntimeException('No completed ZIP was produced.');
            }

            $complete = true;

            return $path;
        } finally {
            if (! $complete) {
                if ($open) {
                    try {
                        $zip->unchangeAll();
                        $zip->close();
                    } catch (Throwable) {
                        // Preserve the original failure and remove the private scratch file.
                    }
                }
                clearstatcache(true, $path);
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }
}
