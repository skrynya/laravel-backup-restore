<?php

declare(strict_types=1);

use Skrynya\Laravel\BackupRestore\Archive\ZipArchiveBuilder;
use Skrynya\Laravel\BackupRestore\Archive\ZipMemberReader;
use Skrynya\Laravel\BackupRestore\Exceptions\UnableToFinalizeTemporaryZipFileException;
use Skrynya\Laravel\BackupRestore\Json\JsonTableWriter;
use Skrynya\Laravel\BackupRestore\Manifest\BackupManifestData;
use Skrynya\Laravel\BackupRestore\Manifest\ManifestJson;

function expectWriterValue(mixed $expected, mixed $actual): void
{
    expect($actual)->toBe($expected);
}

function addZipFixtureEntry(ZipArchive $zip, string $name, string $data): void
{
    if (! $zip->addFromString($name, $data)) {
        throw new RuntimeException('Fixture ZIP entry could not be written.');
    }
}

it('preserves JSON bytes and digest and round-trips ZIP content', function (array $rows): void {
    $writer = new JsonTableWriter;
    $manifest = new ManifestJson;
    $builder = new ZipArchiveBuilder;

    $stream = fopen('php://memory', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Cannot open fixture stream.');
    }

    try {
        $lazyRows = static function () use ($rows): Generator {
            yield from $rows;
        };
        $result = $writer->write($stream, $lazyRows());
        rewind($stream);
        $bytes = stream_get_contents($stream);
        expectWriterValue(json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $bytes);
        expectWriterValue(['row_count' => count($rows), 'sha256' => hash('sha256', $bytes)], $result);
    } finally {
        fclose($stream);
    }

    $fields = ['version' => '1.0.0', 'note' => 'Синтетичний', 'stats' => ['items' => count($rows)], 'checksums' => ['data/items.json' => $result['sha256']]];
    $legacy = json_encode($fields, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    expectWriterValue($legacy, $manifest->encode(BackupManifestData::fromArray($fields)));
    $path = $builder->build(__DIR__, static function (ZipArchive $zip) use ($bytes, $manifest, $fields): void {
        addZipFixtureEntry($zip, 'data/items.json', $bytes);
        addZipFixtureEntry($zip, 'manifest.json', $manifest->encode(BackupManifestData::fromArray($fields)));
    });

    try {
        $zip = new ZipArchive;
        expectWriterValue(true, $zip->open($path, ZipArchive::RDONLY));
        try {
            expectWriterValue($legacy, $zip->getFromName('manifest.json'));
            expectWriterValue($bytes, $zip->getFromName('data/items.json'));
            expectWriterValue($rows, iterator_to_array((new ZipMemberReader)->objectRows($zip, 'data/items.json')));
        } finally {
            $zip->close();
        }
    } finally {
        unlink($path);
    }
})->with([
    'empty' => [[]],
    'populated' => [[
        ['id' => 9007199254740993, 'label' => 'Ґанок 🗃️', 'path' => '/media/file', 'note' => null],
        ['id' => '2', 'metadata' => ['a' => true, 'b' => 1.2]],
    ]],
]);

it('cleans up when building fails or yields an empty archive', function (string $case, string $exception, ?string $message): void {
    $builder = new ZipArchiveBuilder;
    $manifest = new ManifestJson;
    $before = glob(__DIR__.'/backup-*');

    // libzip can remove an empty archive during close. Only handle the
    // builder's suppressed cleanup of that already-removed fixture here.
    $previous = null;
    $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous): bool {
        if ($severity === E_WARNING && (error_reporting() & E_WARNING) === 0
            && str_ends_with($file, '/src/Archive/ZipArchiveBuilder.php')
            && str_starts_with($message, 'unlink('.__DIR__.'/backup-')
            && str_ends_with($message, 'No such file or directory')) {
            return true;
        }

        return $previous !== null && $previous($severity, $message, $file, $line) === true;
    }, E_WARNING);
    $failure = null;
    try {
        $builder->build(__DIR__, static function (ZipArchive $zip) use ($case, $manifest): void {
            if ($case === 'empty') {
                return;
            }
            addZipFixtureEntry($zip, 'data/items.json', '[]');
            if ($case === 'manifest') {
                $manifest->encode(BackupManifestData::fromArray(['version' => '1.0.0', 'stats' => [], 'checksums' => [], 'note' => "\xc3\x28"]));
            }
            throw new LogicException('Fixture write failed.');
        });
    } catch (Throwable $caught) {
        $failure = $caught;
    } finally {
        restore_error_handler();
    }

    expect($failure === null ? null : $failure::class)->toBe($exception);
    if ($message !== null) {
        expect($failure?->getMessage())->toBe($message);
    }

    expect(glob(__DIR__.'/backup-*'))->toBe($before);
})->with([
    'populate callback fails' => ['populate', LogicException::class, 'Fixture write failed.'],
    'manifest serialization fails' => ['manifest', JsonException::class, null],
    'empty archive' => ['empty', RuntimeException::class, 'No completed ZIP was produced.'],
]);

it('defers file reads until close and cleans up after a finalization failure', function (): void {
    $builder = new ZipArchiveBuilder;
    $before = glob(__DIR__.'/backup-*');
    $source = tempnam(__DIR__, 'member-');
    if ($source === false) {
        throw new RuntimeException('Cannot stage member fixture.');
    }
    try {
        $bytes = '[{"id":1}]';
        file_put_contents($source, $bytes);
        $path = $builder->build(__DIR__, static function (ZipArchive $zip) use ($source): void {
            expectWriterValue(true, $zip->addFile($source, 'data/items.json'));
        });
        try {
            $zip = new ZipArchive;
            expectWriterValue(true, $zip->open($path, ZipArchive::RDONLY));
            try {
                expectWriterValue($bytes, $zip->getFromName('data/items.json'));
            } finally {
                $zip->close();
            }
            expectWriterValue(true, is_file($source));
        } finally {
            unlink($path);
        }

        // libzip reads an addFile member at finalization; force its input to vanish.
        $previous = null;
        $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous): bool {
            if (str_ends_with($file, '/src/Archive/ZipArchiveBuilder.php') && str_starts_with($message, 'ZipArchive::close():')) {
                return true;
            }

            return $previous !== null && $previous($severity, $message, $file, $line) === true;
        }, E_WARNING);
        try {
            try {
                $builder->build(__DIR__, static function (ZipArchive $zip) use ($source): void {
                    expectWriterValue(true, $zip->addFile($source, 'data/items.json'));
                    expectWriterValue(true, unlink($source));
                });
                throw new LogicException('Expected a failed ZIP finalization.');
            } catch (UnableToFinalizeTemporaryZipFileException $exception) {
                expectWriterValue('Unable to finalize the temporary ZIP file.', $exception->getMessage());
            }
        } finally {
            restore_error_handler();
        }
        expectWriterValue($before, glob(__DIR__.'/backup-*'));
    } finally {
        if (is_file($source)) {
            unlink($source);
        }
    }
});
