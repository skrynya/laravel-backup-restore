<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Assert;
use Skrynya\Laravel\BackupRestore\BackupServiceProvider;
use Skrynya\Laravel\BackupRestore\Datasets\DatasetRegistry;
use Skrynya\Laravel\BackupRestore\Storage\ArchiveStorage;

function expectLaravelCondition(bool $valid, string $description): void
{
    Assert::assertTrue($valid, $description);
}

it('registers the Laravel provider for cached and uncached configuration', function (bool $cached): void {
    $app = new class(dirname(__DIR__), $cached) extends Application
    {
        public function __construct(string $path, private readonly bool $cached)
        {
            parent::__construct($path);
        }

        public function configurationIsCached()
        {
            return $this->cached;
        }
    };

    $overrides = ['storage' => ['disk' => 'custom'], 'datasets' => [], 'import' => ['profiles' => []]];
    $app->instance('config', new Repository(['backup_import' => $overrides]));
    $app->register(BackupServiceProvider::class);
    $app->boot();
    $expected = $cached ? $overrides : array_replace_recursive(require __DIR__.'/../config/backup_import.php', $overrides);
    expectLaravelCondition($app['config']->get('backup_import') === $expected, 'Unexpected merged configuration.');
    expectLaravelCondition($app->make(DatasetRegistry::class)->tables() === [], 'An empty datasets map selected tables.');
    $app['config']->set('backup_import.datasets', ['parents' => [], 'children' => ['except' => ['token']]]);
    $registry = $app->make(DatasetRegistry::class);
    expectLaravelCondition($registry->tables() === ['parents', 'children'], 'Registry did not use the ordered configuration.');
    expectLaravelCondition($registry->redact('children', ['id' => 1, 'token' => 'fixture']) === ['id' => 1, 'token' => null], 'Configured column was not nulled.');

    expectLaravelCondition(
        ServiceProvider::pathsToPublish(BackupServiceProvider::class, 'backup-import-config') === [
            dirname(__DIR__).'/src/../config/backup_import.php' => $app->configPath('backup_import.php'),
        ],
        'Config publication path is wrong.',
    );
})->with(['uncached' => false, 'cached' => true]);

it('streams bytes to a local Laravel disk and closes resources on write failure', function (): void {
    $tempPath = tempnam(__DIR__, 'source-');
    if ($tempPath === false) {
        throw new RuntimeException('Cannot create source fixture.');
    }
    $root = $tempPath.'-disk';
    $key = 'backups/fixture.zip';
    try {
        $data = str_repeat("synthetic\0archive", 65_536);
        file_put_contents($tempPath, $data);
        $adapter = new LocalFilesystemAdapter($root);
        $filesystem = new Filesystem($adapter);
        $storage = new ArchiveStorage;
        $disk = new FilesystemAdapter($filesystem, $adapter);

        expectLaravelCondition($storage->store($disk, $key, $tempPath) === ['key' => $key, 'size_bytes' => strlen($data)], 'Incorrect write metadata.');
        expectLaravelCondition($disk->get($key) === $data && is_file($tempPath), 'Streamed bytes or source cleanup changed.');

        foreach ([false, true] as $throws) {
            $failure = new class($filesystem, $adapter, $throws) extends FilesystemAdapter
            {
                public mixed $seen = null;

                public function __construct(Filesystem $filesystem, LocalFilesystemAdapter $adapter, private readonly bool $throws)
                {
                    parent::__construct($filesystem, $adapter);
                }

                public function put($path, $contents, $options = [])
                {
                    $this->seen = $contents;
                    expectLaravelCondition(is_resource($contents), 'Expected open resource during storage call.');

                    if ($this->throws) {
                        throw new LogicException('synthetic disk error');
                    }

                    return false;
                }
            };
            try {
                $storage->store($failure, $key, $tempPath);
                throw new DomainException('Write failure was not propagated.');
            } catch (RuntimeException|LogicException $exception) {
                expectLaravelCondition($exception::class === ($throws ? LogicException::class : RuntimeException::class), 'Unexpected write error type.');
                expectLaravelCondition($failure->seen !== null && ! is_resource($failure->seen), 'Stream was not closed.');
            }
        }
    } finally {
        if (is_dir($root)) {
            $filesystem->deleteDirectory('backups');
            rmdir($root);
        }
        unlink($tempPath);
    }
});
