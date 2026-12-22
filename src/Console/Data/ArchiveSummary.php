<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Data;

use Skrynya\Laravel\BackupRestore\Manifest\BackupManifestData;

final readonly class ArchiveSummary
{
    public function __construct(
        public string $filename,
        public int $sizeBytes,
        public string $createdAt,
        public ?BackupManifestData $manifest = null,
        public bool $isValid = false,
        public bool $isEncrypted = false,
    ) {}
}
