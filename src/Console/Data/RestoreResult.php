<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Data;

final readonly class RestoreResult
{
    public function __construct(
        public bool $completed,
        public int $restoredMediaCount = 0,
        public ?string $snapshotFilename = null,
    ) {}
}
