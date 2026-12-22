<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Commands;

use Skrynya\Laravel\BackupRestore\Console\Contracts\BackupConsoleHandler;
use Skrynya\Laravel\BackupRestore\Console\Data\RestoreBackupOptions;

final class BackupRestoreCommand extends BackupCommand
{
    protected $signature = 'backup:restore
        {filename? : Host-approved backup filename or reference}
        {--force : Skip interactive confirmation}
        {--without-media : Skip media}
        {--with-private-photos : Restore private photos}
        {--without-private-photos : Skip private photos}
        {--no-snapshot : Request skipping the safety snapshot}
        {--confirm-replicas-drained : Operator confirms all replicas have been drained}';

    protected $description = 'Inspect and restore a backup archive';

    public function handle(): int
    {
        if ($this->conflictingPhotos()) {
            return self::FAILURE;
        }

        return $this->perform(function (BackupConsoleHandler $handler): int {
            $filename = $this->argument('filename');
            if ($filename === null || trim($filename) === '') {
                if (! $this->input->isInteractive()) {
                    $this->error(__('backup-import::console.filename_required'));

                    return self::FAILURE;
                }

                $archives = array_values(array_filter($handler->list(), static fn ($archive) => $archive->isValid));
                if ($archives === []) {
                    $this->warn(__('backup-import::console.empty'));

                    return self::FAILURE;
                }

                $choices = [];
                foreach ($archives as $index => $archive) {
                    $choices[] = ($index + 1).'. '.$this->display($archive->filename);
                }

                $selection = $this->choice(__('backup-import::console.select'), $choices);
                $index = array_search($selection, $choices, true);
                if ($index === false) {
                    return self::FAILURE;
                }
                $filename = $archives[$index]->filename;
            }

            $manifest = $handler->inspect($filename);
            $this->table(['Property', 'Value'], [
                ['Version', $this->display($manifest->version)],
                ['App version', $this->display($manifest->appVersion ?? '—')],
                ['Created at', $this->display($manifest->createdAt ?? '—')],
                ['Environment', $this->display($manifest->environment ?? '—')],
            ]);

            if (! $this->option('force')) {
                if (! $this->input->isInteractive() || ! $this->confirm(__('backup-import::console.confirm_restore'), false)) {
                    $this->warn(__('backup-import::console.cancelled'));

                    return self::FAILURE;
                }
            }

            $result = $handler->restore($filename, new RestoreBackupOptions(
                restoreMedia: ! $this->option('without-media'),
                createSafetySnapshot: ! $this->option('no-snapshot'),
                replicasDrained: $this->option('confirm-replicas-drained') === true,
                restorePrivatePhotos: $this->privatePhotos(),
            ), $manifest);

            if ($result->snapshotFilename !== null) {
                $this->line(__('backup-import::console.snapshot').' '.$this->display($result->snapshotFilename));
            }
            $this->line(__('backup-import::console.media_count').' '.$result->restoredMediaCount);

            if (! $result->completed) {
                $this->error(__('backup-import::console.incomplete'));

                return self::FAILURE;
            }

            $this->info(__('backup-import::console.restored'));

            return self::SUCCESS;
        });
    }
}
