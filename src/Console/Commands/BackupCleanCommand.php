<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Commands;

use Skrynya\Laravel\BackupRestore\Console\Contracts\BackupConsoleHandler;

final class BackupCleanCommand extends BackupCommand
{
    protected $signature = 'backup:clean
        {--keep=10 : Number of latest eligible archives to retain}
        {--force : Skip interactive confirmation}';

    protected $description = 'Clean up old managed backup archives';

    public function handle(): int
    {
        $keep = filter_var($this->option('keep'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($keep === false) {
            $this->error(__('backup-import::console.invalid_keep'));

            return self::FAILURE;
        }

        return $this->perform(function (BackupConsoleHandler $handler) use ($keep): int {
            if (! $this->option('force') && (! $this->input->isInteractive() || ! $this->confirm(__('backup-import::console.confirm_clean', ['keep' => $keep]), false))) {
                $this->warn(__('backup-import::console.cancelled'));

                return self::FAILURE;
            }

            $removed = $handler->clean($keep);
            $this->info(__('backup-import::console.cleaned', ['count' => $removed]));

            return self::SUCCESS;
        });
    }
}
