<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Encryption;

use Closure;
use LogicException;
use SensitiveParameter;
use Skrynya\Laravel\BackupRestore\Archive\ZipArchiveBuilder;
use Skrynya\Laravel\BackupRestore\Exceptions\ArchiveEncryptionException;
use ZipArchive;

final class EncryptedZipArchive
{
    private string $key;

    public function __construct(private readonly ZipArchiveBuilder $builder, #[SensitiveParameter] mixed $key)
    {
        if (! is_string($key) || trim($key) === '' || strlen($key) > 1024 || str_contains($key, "\0")) {
            throw new ArchiveEncryptionException('A valid backup archive encryption key must be configured.');
        }

        $this->key = $key;
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }

    public function __serialize(): never
    {
        throw new LogicException('Resolve the ZIP encryption service at runtime; it must not be serialized.');
    }

    /**
     * Build a private temporary archive and verify AES-256 metadata on disk
     * before returning the path. The callback owns the manifest and must not
     * close or publish the archive. Use file members, not directory entries.
     *
     * @param  Closure(ZipArchive):void  $populate
     */
    public function build(string $privateDirectory, Closure $populate): string
    {
        if (! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true)) {
            throw new ArchiveEncryptionException('ZIP AES-256 encryption is not supported here.');
        }

        $path = $this->builder->build($privateDirectory, function (ZipArchive $zip) use ($populate): void {
            $populate($zip);
            if ($zip->numFiles === 0) {
                throw new ArchiveEncryptionException('The encrypted archive contains no files.');
            }

            $this->configurePassword($zip);
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                if ($name === false || str_ends_with($name, '/') || ! $zip->setEncryptionIndex($index, ZipArchive::EM_AES_256)) {
                    throw new ArchiveEncryptionException('Unable to encrypt every ZIP member.');
                }
            }
        });

        $verified = false;
        try {
            $this->withArchive($path, static fn (ZipArchive $zip): null => null);
            $verified = true;

            return $path;
        } finally {
            if (! $verified && is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Open a local AES-256 ZIP and configure its decryption key. A successful
     * open does not validate the key: the callback must read and validate the
     * required members before trusting the archive or making any writes.
     *
     * @template T
     *
     * @param  Closure(ZipArchive):T  $read
     * @return T
     */
    public function withArchive(string $path, Closure $read): mixed
    {
        if (! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, false)) {
            throw new ArchiveEncryptionException('ZIP AES-256 decryption is not supported here.');
        }

        $zip = new ZipArchive;
        if (@$zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ArchiveEncryptionException('Unable to open the encrypted ZIP.');
        }

        try {
            if ($zip->numFiles === 0) {
                throw new ArchiveEncryptionException('The encrypted archive contains no files.');
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if (($entry['encryption_method'] ?? null) !== ZipArchive::EM_AES_256) {
                    throw new ArchiveEncryptionException('Every ZIP member must use AES-256 encryption.');
                }
            }

            $this->configurePassword($zip);

            return $read($zip);
        } finally {
            $zip->close();
        }
    }

    private function configurePassword(ZipArchive $zip): void
    {
        if (! $zip->setPassword($this->key)) {
            throw new ArchiveEncryptionException('Unable to configure the ZIP encryption key.');
        }
    }
}
