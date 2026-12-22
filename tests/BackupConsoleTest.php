<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Console\Application as Artisan;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Translation\TranslationServiceProvider;
use Skrynya\Laravel\BackupRestore\BackupServiceProvider;
use Skrynya\Laravel\BackupRestore\Console\Contracts\BackupConsoleHandler;
use Skrynya\Laravel\BackupRestore\Console\Data\ArchiveSummary;
use Skrynya\Laravel\BackupRestore\Console\Data\CreateBackupOptions;
use Skrynya\Laravel\BackupRestore\Console\Data\RestoreBackupOptions;
use Skrynya\Laravel\BackupRestore\Console\Data\RestoreResult;
use Skrynya\Laravel\BackupRestore\Manifest\BackupManifestData;
use Symfony\Component\Console\Tester\CommandTester;

function backupConsoleApplication(bool $enabled): Application
{
    Artisan::forgetBootstrappers();
    $app = new Application(dirname(__DIR__));
    $app->instance('config', new Repository([
        'app' => ['locale' => 'en', 'fallback_locale' => 'en'],
        'backup_import' => ['console' => ['enabled' => $enabled]],
    ]));
    $app->register(FilesystemServiceProvider::class);
    $app->register(TranslationServiceProvider::class);
    $app->register(BackupServiceProvider::class);
    $app->boot();

    return $app;
}

final class FixtureBackupConsoleHandler implements BackupConsoleHandler
{
    public array $calls = [];
    public bool $valid = true;
    public bool $completed = true;

    public function manifest(): BackupManifestData
    {
        return BackupManifestData::fromArray([
            'version' => '1.0.0', 'stats' => [], 'checksums' => [], 'includes_media' => true,
        ]);
    }

    public function create(CreateBackupOptions $options): ArchiveSummary
    {
        $this->calls[] = ['create', $options];

        return new ArchiveSummary('fixture.zip', 123, '2026-12-22', $this->manifest(), $this->valid);
    }

    public function list(): array
    {
        $this->calls[] = ['list'];

        return [new ArchiveSummary('fixture.zip', 123, '2026-12-22', $this->manifest(), $this->valid)];
    }

    public function inspect(string $filename): BackupManifestData
    {
        $this->calls[] = ['inspect', $filename];
        if (! $this->valid) {
            throw new RuntimeException('synthetic-secret');
        }

        return $this->manifest();
    }

    public function restore(string $filename, RestoreBackupOptions $options, BackupManifestData $inspected): RestoreResult
    {
        $this->calls[] = ['restore', $filename, $options, $inspected->version];

        return new RestoreResult($this->completed, 3, 'snapshot.zip');
    }

    public function clean(int $keep): int
    {
        $this->calls[] = ['clean', $keep];

        return 2;
    }
}

beforeEach(function (): void {
    $this->app = backupConsoleApplication(true);
    $this->handler = new FixtureBackupConsoleHandler;
    $this->app->instance(BackupConsoleHandler::class, $this->handler);
    $this->artisan = new Artisan($this->app, new Dispatcher($this->app), '13');
});

afterEach(function (): void {
    Artisan::forgetBootstrappers();
});

it('registers commands only when explicitly enabled', function (): void {
    $disabled = backupConsoleApplication(false);
    $console = new Artisan($disabled, new Dispatcher($disabled), '13');

    foreach (['backup:create', 'backup:list', 'backup:restore', 'backup:clean'] as $name) {
        expect($this->artisan->has($name))->toBeTrue()
            ->and($console->has($name))->toBeFalse();
    }
});

it('fails closed when a console handler is not bound', function (): void {
    $this->app->offsetUnset(BackupConsoleHandler::class);
    expect($this->artisan->call('backup:list'))->toBe(1)
        ->and($this->artisan->output())->toContain('not configured')
        ->and($this->handler->calls)->toBe([]);
});

it('creates and lists archives while honoring default and explicit media options', function (): void {
    expect($this->artisan->call('backup:create', ['--name' => 'fixture.zip', '--no-media' => true, '--note' => 'test', '--without-private-photos' => true]))->toBe(0)
        ->and($this->handler->calls[0][1])->toEqual(new CreateBackupOptions('fixture.zip', false, 'test', false))
        ->and($this->artisan->output())->toContain('fixture.zip');
    expect($this->artisan->call('backup:create'))->toBe(0)
        ->and($this->handler->calls[1][1])->toEqual(new CreateBackupOptions);
    expect($this->artisan->call('backup:list'))->toBe(0)
        ->and($this->artisan->output())->toContain('fixture.zip', '1.0.0', 'Valid');
});

it('rejects contradictory photo flags without calling the handler', function (): void {
    foreach (['backup:create', 'backup:restore'] as $name) {
        expect($this->artisan->call($name, ['--with-private-photos' => true, '--without-private-photos' => true]))->toBe(1);
    }
    expect($this->handler->calls)->toBe([]);
});

it('inspects before restoration and requires explicit force in noninteractive mode', function (): void {
    expect($this->artisan->call('backup:restore', ['filename' => 'fixture.zip', '--no-interaction' => true]))->toBe(1)
        ->and($this->handler->calls)->toBe([['inspect', 'fixture.zip']]);

    expect($this->artisan->call('backup:restore', ['--force' => true, '--no-interaction' => true]))->toBe(1)
        ->and($this->handler->calls)->toHaveCount(1);

    expect($this->artisan->call('backup:restore', [
        'filename' => 'fixture.zip', '--force' => true, '--without-media' => true,
        '--no-snapshot' => true, '--confirm-replicas-drained' => true, '--without-private-photos' => true,
    ]))->toBe(0)
        ->and($this->handler->calls[1])->toBe(['inspect', 'fixture.zip'])
        ->and($this->handler->calls[2][0])->toBe('restore')
        ->and($this->handler->calls[2][2])->toEqual(new RestoreBackupOptions(false, false, true, false))
        ->and($this->handler->calls[2][3])->toBe('1.0.0')
        ->and($this->artisan->output())->toContain('snapshot.zip');
});

it('fails safely on an invalid archive and on an incomplete restore', function (): void {
    $this->handler->valid = false;
    $parameters = ['filename' => 'fixture.zip', '--force' => true];
    expect($this->artisan->call('backup:restore', $parameters))->toBe(1)
        ->and($this->artisan->output())->not->toContain('synthetic-secret')
        ->and($this->handler->calls)->toBe([['inspect', 'fixture.zip']]);

    $this->handler->valid = true;
    $this->handler->completed = false;
    expect($this->artisan->call('backup:restore', $parameters))->toBe(1)
        ->and($this->artisan->output())->toContain('did not complete')
        ->and($this->artisan->output())->not->toContain('completed successfully');
});

it('allows interactive archive selection and respects declined confirmation', function (): void {
    $tester = new CommandTester($this->artisan->find('backup:restore'));
    $tester->setInputs(['0', 'no']);
    expect($tester->execute([]))->toBe(1)
        ->and($this->handler->calls)->toBe([['list'], ['inspect', 'fixture.zip']]);
});

it('validates retention and never deletes without confirmation or force', function (): void {
    foreach (['0', '-1', 'garbage', '1.5'] as $keep) {
        expect($this->artisan->call('backup:clean', ['--keep' => $keep, '--force' => true]))->toBe(1);
    }
    expect($this->artisan->call('backup:clean', ['--no-interaction' => true]))->toBe(1)
        ->and($this->handler->calls)->toBe([]);
    expect($this->artisan->call('backup:clean', ['--force' => true, '--keep' => '5']))->toBe(0)
        ->and($this->handler->calls)->toBe([['clean', 5]]);
});

it('ships identical localized console message keys', function (): void {
    expect(array_keys(require __DIR__.'/../lang/en/console.php'))->toBe(array_keys(require __DIR__.'/../lang/uk/console.php'));
    $this->app->setLocale('uk');
    expect($this->artisan->call('backup:clean', ['--keep' => '0']))->toBe(1)
        ->and($this->artisan->output())->toContain('додатним цілим числом');
});
