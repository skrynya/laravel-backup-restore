<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Console\Commands;

use Closure;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Skrynya\Laravel\BackupRestore\Console\Contracts\BackupConsoleHandler;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

abstract class BackupCommand extends Command
{
    protected function perform(Closure $operation): int
    {
        if (! $this->laravel->bound(BackupConsoleHandler::class)) {
            $this->error(__('backup-import::console.not_configured'));

            return self::FAILURE;
        }

        try {
            return $operation($this->laravel->make(BackupConsoleHandler::class));
        } catch (Throwable) {
            // Handler exceptions may contain credentials, archive contents or SQL bindings.
            $this->error(__('backup-import::console.failed'));

            return self::FAILURE;
        }
    }

    protected function privatePhotos(): ?bool
    {
        $with = $this->option('with-private-photos') === true;
        $without = $this->option('without-private-photos') === true;

        if ($with && $without) {
            throw new InvalidArgumentException('Conflicting private media options.');
        }

        return $with ? true : ($without ? false : null);
    }

    protected function conflictingPhotos(): bool
    {
        if ($this->option('with-private-photos') && $this->option('without-private-photos')) {
            $this->error(__('backup-import::console.conflicting_photos'));

            return true;
        }

        return false;
    }

    protected function display(string $value): string
    {
        return OutputFormatter::escape((string) preg_replace('/[\x00-\x1f\x7f]/', '?', $value));
    }
}
