<?php

namespace Skrynya\Laravel\BackupRestore;

use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Skrynya\Laravel\BackupRestore\Archive\ZipArchiveBuilder;
use Skrynya\Laravel\BackupRestore\Console\Commands\BackupCleanCommand;
use Skrynya\Laravel\BackupRestore\Console\Commands\BackupCreateCommand;
use Skrynya\Laravel\BackupRestore\Console\Commands\BackupListCommand;
use Skrynya\Laravel\BackupRestore\Console\Commands\BackupRestoreCommand;
use Skrynya\Laravel\BackupRestore\Datasets\DatasetRegistry;
use Skrynya\Laravel\BackupRestore\Encryption\EncryptedZipArchive;

/** Loads configuration and translations with opt-in Artisan commands; HTTP routes remain explicit. */
final class BackupServiceProvider extends ServiceProvider
{
    private const string CONFIG = __DIR__.'/../config/backup_import.php';

    public function register(): void
    {
        $this->app->bind(DatasetRegistry::class, static function ($app): DatasetRegistry {
            $datasets = $app->make('config')->get('backup_import.datasets', []);
            if (! is_array($datasets)) {
                throw new InvalidArgumentException('backup_import.datasets must be an ordered map.');
            }

            return new DatasetRegistry($datasets);
        });

        $this->app->bind(EncryptedZipArchive::class, static fn ($app): EncryptedZipArchive => new EncryptedZipArchive(
            $app->make(ZipArchiveBuilder::class),
            $app->make('config')->get('backup_import.archive.encryption_key'),
        ));

        if ($this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make('config');
        $overrides = $config->get('backup_import', []);
        $merged = array_replace_recursive(require self::CONFIG, $overrides);

        // These sections are registries, not inheritable defaults.
        if (array_key_exists('datasets', $overrides)) {
            $merged['datasets'] = $overrides['datasets'];
        }
        if (is_array($overrides['import'] ?? null) && array_key_exists('profiles', $overrides['import'])) {
            $merged['import']['profiles'] = $overrides['import']['profiles'];
        }

        $config->set('backup_import', $merged);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'backup-import');
        $this->publishes([self::CONFIG => $this->app->configPath('backup_import.php')], 'backup-import-config');

        if ($this->app->runningInConsole() && $this->app['config']->get('backup_import.console.enabled') === true) {
            $this->commands([BackupCreateCommand::class, BackupListCommand::class, BackupRestoreCommand::class, BackupCleanCommand::class]);
        }
    }
}
