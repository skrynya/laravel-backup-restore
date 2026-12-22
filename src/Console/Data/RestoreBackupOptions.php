<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Data;

final readonly class RestoreBackupOptions
{
    public function __construct(
        public bool $restoreMedia = true,
        public bool $createSafetySnapshot = true,
        public bool $replicasDrained = false,
        public ?bool $restorePrivatePhotos = null,
    ) {}
}
