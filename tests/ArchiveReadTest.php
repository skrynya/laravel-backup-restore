<?php

declare(strict_types=1);

use Skrynya\Laravel\BackupRestore\Archive\ZipInspection;
use Skrynya\Laravel\BackupRestore\Archive\ZipMemberReader;
use Skrynya\Laravel\BackupRestore\Exceptions\ZipMemberException;
use Skrynya\Laravel\BackupRestore\Json\JsonObjectStream;

function withJson(string $json, Closure $read): mixed
{
    $stream = fopen('php://memory', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Cannot open fixture stream.');
    }

    try {
        fwrite($stream, $json);
        rewind($stream);

        return $read($stream, strlen($json));
    } finally {
        fclose($stream);
    }
}

function readRows(string $json, ?int $declared = null, array $options = []): array
{
    return withJson($json, static fn ($stream, $length): array => iterator_to_array(
        JsonObjectStream::rows($stream, $declared ?? $length, 1_048_576, ...$options),
    ));
}

function expectArchiveValue(mixed $expected, mixed $actual): void
{
    expect($actual)->toBe($expected);
}

function rejected(Closure $action): void
{
    expect($action)->toThrow(function (InvalidArgumentException $failure): void {
        expect($failure->getMessage())->toBe(JsonObjectStream::INVALID);
    });
}

it('row order, Unicode, exact integer, missing attributes', function (): void {
    $rows = [['id' => 9007199254740993, 'meta' => ['name' => 'Ґанок🗃️']], ['id' => '9']];
    expectArchiveValue($rows, readRows(" \t".json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\r\n"));
    expectArchiveValue([], readRows(' [ ] '));
});

it('lazy iteration leaves a caller-owned stream open', function (): void {
    withJson('[{"id":1}]', static function ($stream, int $length): void {
        $rows = JsonObjectStream::rows($stream, $length, $length);
        expectArchiveValue(0, ftell($stream));
        expectArchiveValue([['id' => 1]], iterator_to_array($rows));
        expectArchiveValue(true, is_resource($stream));
    });
});

it('archive size, depth, row length, and token limits', function (): void {
    rejected(static fn () => readRows('[{"id":1}]', 2));
    rejected(static fn () => readRows('[{"id":1}]', 100));
    rejected(static fn () => readRows('[{"id":1}]', options: ['maxRowBytes' => 4]));
    rejected(static fn () => readRows('[{"id":[[1]]}]', options: ['maxDepth' => 3]));
    rejected(static fn () => readRows('[{"id":1,"extra":[1,2]}]', options: ['maxRowTokens' => 5]));
    withJson('[{"id":1}]', static function ($stream, int $length): void {
        rejected(static fn () => iterator_to_array(JsonObjectStream::rows($stream, $length, $length - 1)));
    });
});

it('malformed arrays and documents fail after exhaustion', function (): void {
    foreach (['', '{}', '[null]', '[{}]', '[{"0":1}]', '[{"id":1},]', '[{"id":1}', '[{"id":1}]extra'] as $bad) {
        rejected(static fn () => readRows($bad));
    }
});

it('selected keys are unique across escapes and project selectively', function (): void {
    $opts = ['distinctKeys' => ['id' => true], 'project' => true];
    expectArchiveValue([['id' => 1]], readRows('[{"id":1,"extra":2}]', options: $opts));
    rejected(static fn () => readRows('[{"id":1,"i\u0064":2}]', options: $opts));
    expectArchiveValue([['id' => 2, 'extra' => 3]], readRows('[{"id":1,"id":2,"extra":3}]'));
});

it('object and prefix modes remain distinct', function (): void {
    withJson('{"version":"1.0.0","meta":{"count":2}}', static function ($stream, int $length): void {
        expectArchiveValue(['version' => '1.0.0', 'meta' => ['count' => 2]], JsonObjectStream::documentObject($stream, $length, ['version' => true]));
    });
    withJson('{"version":"1.0.0","version":"2.0.0"}', static function ($stream, int $length): void {
        rejected(static fn () => JsonObjectStream::documentObject($stream, $length, ['version' => true]));
    });
    withJson('[{"id":1}', static function ($stream, int $length): void {
        expectArchiveValue(true, JsonObjectStream::beginsWithRow($stream, $length));
        rewind($stream);
        rejected(static fn () => iterator_to_array(JsonObjectStream::rows($stream, $length, $length)));
    });
});

it('raw row decoder sees the original bytes and has a total budget', function (): void {
    $decode = static fn (string $raw): array => ['raw' => $raw];
    $json = '[{"value":1e0},{"value":1.00}]';
    withJson($json, static function ($stream, int $length) use ($decode): void {
        expectArchiveValue([['raw' => '{"value":1e0}'], ['raw' => '{"value":1.00}']], iterator_to_array(
            JsonObjectStream::rowsWithDecoder($stream, $length, $length, $decode, 6),
        ));
        rewind($stream);
        rejected(static fn () => iterator_to_array(
            JsonObjectStream::rowsWithDecoder($stream, $length, $length, $decode, 5),
        ));
    });
});

it('string framing across stream chunks', function (): void {
    $rows = [['note' => str_repeat('x', 32_755).'"\\Ґ']];
    expectArchiveValue($rows, readRows(json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
});

it('ZIP members preserve rows and classify empty or invalid input', function (): void {
    $path = tempnam(__DIR__, 'zip-');
    if ($path === false) {
        throw new RuntimeException('Cannot create ZIP fixture.');
    }

    $zip = new ZipArchive;
    $open = false;
    try {
        expectArchiveValue(true, $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $open = true;
        expectArchiveValue(true, $zip->addFromString('data/items.json', '[{"id":9007199254740993},{"id":2}]'));
        expectArchiveValue(true, $zip->addFromString('data/empty.json', ''));
        expectArchiveValue(true, $zip->addFromString('data/broken.json', '[{"id":1},]'));
        expectArchiveValue(true, $zip->addFromString('data/duplicate.json', '[{"id":1,"id":2}]'));
        expectArchiveValue(true, $zip->close());
        $open = false;

        expectArchiveValue(true, $zip->open($path, ZipArchive::RDONLY));
        $open = true;
        $reader = new ZipMemberReader;
        expectArchiveValue([], iterator_to_array($reader->objectRows($zip, 'data/absent.json')));
        expectArchiveValue([['id' => 9007199254740993], ['id' => 2]], iterator_to_array($reader->objectRows($zip, 'data/items.json')));
        foreach (['empty' => 'empty', 'broken' => 'corrupted', 'duplicate' => 'corrupted'] as $member => $reason) {
            try {
                iterator_to_array($reader->objectRows($zip, "data/{$member}.json", ['id' => true]));
                throw new RuntimeException("Unexpected success for {$member}.");
            } catch (ZipMemberException $exception) {
                expectArchiveValue($reason, $exception->reason);
            }
        }
        $partial = $reader->objectRows($zip, 'data/items.json');
        expectArchiveValue(['id' => 9007199254740993], $partial->current());
        unset($partial);
        expectArchiveValue(true, $zip->close());
        $open = false;
    } finally {
        if ($open) {
            $zip->close();
        }
        unlink($path);
    }
});

it('ZIP member stream open failure maps to unreadable', function (): void {
    $zip = new class extends ZipArchive
    {
        public function statName(string $name, int $flags = 0): array|false
        {
            return ['size' => 10, 'index' => 2];
        }

        public function getStreamIndex(int $index, int $flags = 0): mixed
        {
            expectArchiveValue(2, $index);

            return false;
        }
    };
    try {
        iterator_to_array((new ZipMemberReader)->objectRows($zip, 'data/items.json'));
        throw new RuntimeException('Unexpected success opening unreadable member.');
    } catch (ZipMemberException $exception) {
        expectArchiveValue('unreadable', $exception->reason);
    }
});

it('ZIP inspection verifies bounded reads and streaming checksums', function (): void {
    $path = tempnam(__DIR__, 'inspect-');
    if ($path === false) {
        throw new RuntimeException('Cannot create inspection ZIP.');
    }

    $zip = new ZipArchive;
    try {
        expectArchiveValue(true, $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $bytes = str_repeat('archive fixture', 9_000);
        expectArchiveValue(true, $zip->addFromString('data/sample.json', $bytes));
        expectArchiveValue(true, $zip->addFromString('data/empty.json', ''));
        expectArchiveValue(true, $zip->close());
        expectArchiveValue(true, $zip->open($path, ZipArchive::RDONLY));
        try {
            $inspection = new ZipInspection;
            $size = strlen($bytes);
            expectArchiveValue(false, $inspection->hasDuplicateNames($zip));
            expectArchiveValue($bytes, $inspection->readExact($zip, 0, $size, $size));
            expectArchiveValue('', $inspection->readExact($zip, 1, 0, 0));
            expectArchiveValue(true, $inspection->sha256Matches($zip, 'data/sample.json', hash('sha256', $bytes)));
            expectArchiveValue(false, $inspection->sha256Matches($zip, 'data/sample.json', hash('sha256', $bytes), $size - 1));
            expectArchiveValue(false, $inspection->sha256Matches($zip, 'data/sample.json', hash('sha256', 'different')));
            expectArchiveValue(false, $inspection->sha256Matches($zip, 'data/absent.json', hash('sha256', $bytes)));

            foreach ([[$size, $size - 1, 'size_out_of_bounds'], [$size - 1, $size, 'corrupted'], [$size + 1, $size + 1, 'corrupted']] as [$declared, $cap, $reason]) {
                try {
                    $inspection->readExact($zip, 0, $declared, $cap);
                    throw new RuntimeException('Unexpected successful inspection.');
                } catch (ZipMemberException $exception) {
                    expectArchiveValue($reason, $exception->reason);
                }
            }
        } finally {
            $zip->close();
        }
    } finally {
        unlink($path);
    }
});
