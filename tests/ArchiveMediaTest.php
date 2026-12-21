<?php

declare(strict_types=1);

use Skrynya\Laravel\BackupRestore\Archive\ZipArchiveBuilder;
use Skrynya\Laravel\BackupRestore\Encryption\EncryptedZipArchive;
use Skrynya\Laravel\BackupRestore\Exceptions\ZipMemberException;
use Skrynya\Laravel\BackupRestore\Media\ArchiveMedia;

it('round-trips binary and empty media along with database data', function (bool $encrypt): void {
    $media = new ArchiveMedia;
    $builder = new ZipArchiveBuilder;
    $encrypted = new EncryptedZipArchive($builder, 'synthetic-media-test-key');
    $bytes = str_repeat("\x00\xFF\xD8\xFE", 40000);
    $input = fn () => fopen('data:application/octet-stream;base64,'.base64_encode($bytes), 'rb');
    $sources = ['media/items/photo.jpg' => $input, 'media/empty.txt' => fn () => fopen('php://memory', 'w+b')];
    $path = $media->build($encrypt ? $encrypted : $builder, __DIR__, $sources, function (ZipArchive $zip, array $checksums) use ($bytes) {
        expect($checksums)->toBe([
            'media/items/photo.jpg' => hash('sha256', $bytes),
            'media/empty.txt' => hash('sha256', ''),
        ]);
        expect($zip->addFromString('data/items.json', '[]'))->toBeTrue();
        expect($zip->addFromString('manifest.json', json_encode($checksums, JSON_THROW_ON_ERROR)))->toBeTrue();
    }, strlen($bytes), 2);

    try {
        $read = function (ZipArchive $zip) use ($media, $bytes, $encrypt): void {
            expect($zip->getFromName('data/items.json'))->toBe('[]');
            $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            foreach (['media/items/photo.jpg' => $bytes, 'media/empty.txt' => ''] as $name => $expected) {
                expect($zip->statName($name)['encryption_method'])->toBe($encrypt ? ZipArchive::EM_AES_256 : ZipArchive::EM_NONE);
                expect($media->withVerifiedMember($zip, $name, $manifest[$name], strlen($expected), __DIR__, stream_get_contents(...)))->toBe($expected);
            }
            expect(fn () => $media->withVerifiedMember($zip, 'media/items/photo.jpg', str_repeat('0', 64), strlen($bytes), __DIR__,
                fn () => throw new LogicException('Unexpected consumer call.')))
                ->toThrow(ZipMemberException::class, 'invalid_media_checksum');
            expect(fn () => $media->withVerifiedMember($zip, 'media/items/photo.jpg', $manifest['media/items/photo.jpg'], 1, __DIR__,
                fn () => throw new LogicException('Unexpected consumer call.')))
                ->toThrow(ZipMemberException::class, 'media_limit');
        };
        if ($encrypt) {
            $wrong = new EncryptedZipArchive($builder, 'wrong-synthetic-key');
            expect(fn () => $wrong->withArchive($path, fn (ZipArchive $zip) => $media->withVerifiedMember(
                $zip, 'media/items/photo.jpg', hash('sha256', $bytes), strlen($bytes), __DIR__,
                fn () => throw new LogicException('Unexpected consumer call.'),
            )))->toThrow(ZipMemberException::class);
            $encrypted->withArchive($path, $read);
        } else {
            $zip = new ZipArchive;
            expect($zip->open($path, ZipArchive::RDONLY))->toBeTrue();
            try {
                $read($zip);
            } finally {
                $zip->close();
            }
        }
    } finally {
        unlink($path);
    }
})->with(['plain ZIP' => false, 'encrypted ZIP' => true]);

it('rejects unsafe member names before opening the media source', function (string $name): void {
    $media = new ArchiveMedia;
    expect(fn () => $media->build(new ZipArchiveBuilder, __DIR__, [
        $name => fn () => throw new LogicException('Unexpected opener call.'),
    ], fn () => throw new LogicException('Unexpected populate call.'), 100, 1))
        ->toThrow(ZipMemberException::class, 'invalid_media_name');
})->with(['manifest.json', 'media/../x', '/media/x', 'media/a//x', "media/a\\x", 'media/']);

it('bounds aggregate writes and cleans up on failure', function (int $maxBytes, int $maxFiles): void {
    $media = new ArchiveMedia;
    $before = glob(__DIR__.'/backup-*');
    $first = fopen('data:text/plain,abc', 'rb');
    $second = fopen('data:text/plain,def', 'rb');
    try {
        expect(fn () => $media->build(new ZipArchiveBuilder, __DIR__, [
            'media/a' => fn () => $first,
            'media/b' => fn () => $second,
        ], fn () => throw new LogicException('Unexpected populate call.'), $maxBytes, $maxFiles))
            ->toThrow(ZipMemberException::class, 'media_limit');
        expect(is_resource($first))->toBeFalse()->and(glob(__DIR__.'/backup-*'))->toBe($before);
        if ($maxFiles === 2) {
            expect(is_resource($second))->toBeFalse();
        }
    } finally {
        if (is_resource($second)) {
            fclose($second);
        }
    }
})->with(['bytes' => [5, 2], 'count' => [6, 1]]);

it('supports data-only archives and refuses media injected by the populate callback', function (): void {
    $media = new ArchiveMedia;
    $builder = new ZipArchiveBuilder;
    $path = $media->build($builder, __DIR__, [], function (ZipArchive $zip, array $checksums): void {
        expect($checksums)->toBe([])->and($zip->addFromString('data/items.json', '[]'))->toBeTrue();
    }, 0, 0);
    unlink($path);
    expect(fn () => $media->build($builder, __DIR__, [], fn (ZipArchive $zip) => $zip->addFromString('media/other', 'unexpected'), 0, 0))
        ->toThrow(ZipMemberException::class, 'unexpected_media');
});

it('rejects duplicate media names from a lazy iterator', function (): void {
    $media = new ArchiveMedia;
    $sources = function (): Generator {
        yield 'media/photo' => fn () => fopen('data:text/plain,abc', 'rb');
        yield 'media/photo' => fn () => throw new LogicException('Unexpected opener call.');
    };
    expect(fn () => $media->build(new ZipArchiveBuilder, __DIR__, $sources(), fn () => null, 6, 2))
        ->toThrow(ZipMemberException::class, 'duplicate_media');
});
