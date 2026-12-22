<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Commands;

use Skrynya\Laravel\BackupRestore\Console\Contracts\BackupConsoleHandler;
use Skrynya\Laravel\BackupRestore\Console\Data\CreateBackupOptions;

final class BackupCreateCommand extends BackupCommand
{
    protected $signature = 'backup:create
        {--name= : Custom archive filename}
        {--no-media : Exclude media}
        {--with-private-photos : Include private photos}
        {--without-private-photos : Exclude private photos}
        {--note= : Manifest note}';

    protected $description = 'Create a backup archive';

    public function handle(): int
    {
        if ($this->conflictingPhotos()) {
            return self::FAILURE;
        }

        return $this->perform(function (BackupConsoleHandler $handler): int {
            $result = $handler->create(new CreateBackupOptions(
                filename: $this->option('name'),
                includeMedia: ! $this->option('no-media'),
                note: $this->option('note'),
                includePrivatePhotos: $this->privatePhotos(),
            ));

            if (! $result->isValid) {
                $this->error(__('backup-import::console.failed'));

                return self::FAILURE;
            }

            $this->info(__('backup-import::console.created'));
            $this->line($this->display($result->filename).' ('.$result->sizeBytes.' bytes)');

            return self::SUCCESS;
        });
    }
}
