<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Data;

final readonly class CreateBackupOptions
{
    public function __construct(
        public ?string $filename = null,
        public bool $includeMedia = true,
        public ?string $note = null,
        public ?bool $includePrivatePhotos = null,
    ) {}
}
