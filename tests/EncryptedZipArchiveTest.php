<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Skrynya\Laravel\BackupRestore\Archive\ZipArchiveBuilder;
use Skrynya\Laravel\BackupRestore\Archive\ZipMemberReader;
use Skrynya\Laravel\BackupRestore\BackupServiceProvider;
use Skrynya\Laravel\BackupRestore\Encryption\EncryptedZipArchive;
use Skrynya\Laravel\BackupRestore\Exceptions\ArchiveEncryptionException;
use Skrynya\Laravel\BackupRestore\Exceptions\ZipMemberException;

it('writes AES-256 members that a standard ZIP reader opens with the configured key', function (): void {
    $key = 'synthetic-zip-fixture-key';
    $service = new EncryptedZipArchive(new ZipArchiveBuilder, $key);
    $path = $service->build(__DIR__, static function (ZipArchive $zip): void {
        expect($zip->addFromString('manifest.json', '{"fixture":true}'))->toBeTrue()
            ->and($zip->addFromString('data/items.json', '[{"id":1}]'))->toBeTrue()
            ->and($zip->addFromString('media/empty.txt', ''))->toBeTrue();
    });

    try {
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::RDONLY))->toBeTrue();
        try {
            expect($zip->statName('manifest.json')['encryption_method'])->toBe(ZipArchive::EM_AES_256)
                ->and($zip->statName('data/items.json')['encryption_method'])->toBe(ZipArchive::EM_AES_256)
                ->and($zip->statName('media/empty.txt')['encryption_method'])->toBe(ZipArchive::EM_AES_256)
                ->and(@$zip->getFromName('manifest.json'))->toBeFalse()
                ->and($zip->setPassword($key))->toBeTrue()
                ->and($zip->getFromName('data/items.json'))->toBe('[{"id":1}]');
        } finally {
            $zip->close();
        }
        $rows = $service->withArchive($path, static fn (ZipArchive $archive): array => iterator_to_array(
            (new ZipMemberReader)->objectRows($archive, 'data/items.json'),
        ));
        expect($rows)->toBe([['id' => 1]]);

        $wrong = new EncryptedZipArchive(new ZipArchiveBuilder, 'wrong-fixture-key');
        expect(fn () => $wrong->withArchive($path, static fn (ZipArchive $archive): array => iterator_to_array(
            (new ZipMemberReader)->objectRows($archive, 'data/items.json'),
        )))->toThrow(ZipMemberException::class);
    } finally {
        unlink($path);
    }
});

it('never returns a plain archive through the encrypted API', function (): void {
    $service = new EncryptedZipArchive(new ZipArchiveBuilder, 'synthetic-fixture-key');
    $before = glob(__DIR__.'/backup-*');
    expect(fn () => $service->build(__DIR__, static function (ZipArchive $zip): void {
        expect($zip->addEmptyDir('directory'))->toBeTrue();
    }))->toThrow(ArchiveEncryptionException::class);
    expect(glob(__DIR__.'/backup-*'))->toBe($before);

    $plain = (new ZipArchiveBuilder)->build(__DIR__, static function (ZipArchive $zip): void {
        expect($zip->addFromString('manifest.json', '{"fixture":true}'))->toBeTrue();
    });
    try {
        expect(fn () => $service->withArchive($plain, static fn () => throw new LogicException('Reader must not run.')))
            ->toThrow(ArchiveEncryptionException::class, 'Every ZIP member must use AES-256 encryption.');
    } finally {
        unlink($plain);
    }
});

it('rejects a missing or invalid encryption key', function (mixed $key): void {
    expect(fn () => new EncryptedZipArchive(new ZipArchiveBuilder, $key))
        ->toThrow(ArchiveEncryptionException::class, 'A valid backup archive encryption key must be configured.');
})->with([
    'missing' => [null],
    'blank' => [' '],
    'wrong type' => [true],
    'embedded NUL' => ["test\0suffix"],
    'too long' => [str_repeat('x', 1025)],
]);

it('resolves an encryption key from Laravel configuration', function (bool $cached): void {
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
    $app->instance('config', new Repository);
    $app->register(BackupServiceProvider::class);
    expect(fn () => $app->make(EncryptedZipArchive::class))->toThrow(ArchiveEncryptionException::class);

    $key = 'synthetic-config-fixture-key';
    $app['config']->set('backup_import.archive.encryption_key', $key);
    $path = $app->make(EncryptedZipArchive::class)->build(__DIR__, static function (ZipArchive $zip): void {
        expect($zip->addFromString('manifest.json', '{"test":true}'))->toBeTrue();
    });
    try {
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::RDONLY))->toBeTrue();
        try {
            expect($zip->setPassword($key))->toBeTrue()
                ->and($zip->getFromName('manifest.json'))->toBe('{"test":true}');
        } finally {
            $zip->close();
        }
    } finally {
        unlink($path);
    }
})->with(['uncached' => false, 'cached' => true]);

it('does not serialize the configured key', function (): void {
    $service = new EncryptedZipArchive(new ZipArchiveBuilder, 'synthetic-fixture-key');

    expect($service->__debugInfo())->toBe([])
        ->and(fn () => serialize($service))->toThrow(LogicException::class, 'must not be serialized');
});
