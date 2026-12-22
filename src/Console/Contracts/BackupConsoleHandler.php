<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Contracts;

use Skrynya\Laravel\BackupRestore\Console\Data\ArchiveSummary;
use Skrynya\Laravel\BackupRestore\Console\Data\CreateBackupOptions;
use Skrynya\Laravel\BackupRestore\Console\Data\RestoreBackupOptions;
use Skrynya\Laravel\BackupRestore\Console\Data\RestoreResult;
use Skrynya\Laravel\BackupRestore\Manifest\BackupManifestData;

interface BackupConsoleHandler
{
    /** Create a completed archive using the host's configured storage and encryption policy. */
    public function create(CreateBackupOptions $options): ArchiveSummary;

    /** @return list<ArchiveSummary> */
    public function list(): array;

    /** Resolve a host-approved archive reference and validate it; throw if invalid. */
    public function inspect(string $filename): BackupManifestData;

    /**
     * Restore synchronously. Revalidate the same archive, acquire the host's
     * maintenance/concurrency guards and enforce its snapshot and media policy.
     * Never treat operator assertions as proof of authorization or safety.
     */
    public function restore(string $filename, RestoreBackupOptions $options, BackupManifestData $inspected): RestoreResult;

    /** Delete only eligible managed backups, retaining at least $keep latest. */
    public function clean(int $keep): int;
}
