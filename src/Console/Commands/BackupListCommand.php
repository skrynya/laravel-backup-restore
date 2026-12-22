<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Commands;

use Skrynya\Laravel\BackupRestore\Console\Contracts\BackupConsoleHandler;

final class BackupListCommand extends BackupCommand
{
    protected $signature = 'backup:list';

    protected $description = 'List managed backup archives';

    public function handle(): int
    {
        return $this->perform(function (BackupConsoleHandler $handler): int {
            $archives = $handler->list();

            if ($archives === []) {
                $this->info(__('backup-import::console.empty'));

                return self::SUCCESS;
            }

            $rows = [];
            foreach ($archives as $archive) {
                $rows[] = [
                    $this->display($archive->filename),
                    $archive->sizeBytes,
                    $this->display($archive->createdAt),
                    $this->display($archive->manifest?->version ?? '—'),
                    $archive->manifest?->includesMedia === null ? '—' : ($archive->manifest->includesMedia ? 'Yes' : 'No'),
                    $archive->isEncrypted ? 'AES-256' : 'No',
                    $archive->isValid ? 'Valid' : 'Invalid',
                ];
            }
            $this->table(['Filename', 'Bytes', 'Created at', 'Version', 'Media', 'Encrypted', 'Status'], $rows);

            return self::SUCCESS;
        });
    }
}
