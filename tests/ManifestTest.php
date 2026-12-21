<?php

declare(strict_types=1);

use Skrynya\Laravel\BackupRestore\Exceptions\InvalidManifestException;
use Skrynya\Laravel\BackupRestore\Manifest\BackupManifestData;
use Skrynya\Laravel\BackupRestore\Manifest\ManifestJson;

function validBackupManifestFields(): array
{
    return [
        'version' => '3.1.0',
        'app_version' => '2026.12.1',
        'created_at' => '2026-12-20T12:30:00+00:00',
        'created_by' => ['id' => '9223372036854775807', 'name' => 'Synthetic', 'email' => 'test@example.invalid'],
        'environment' => 'testing',
        'includes_media' => false,
        'stats' => ['items' => 1],
        'checksums' => ['data/items.json' => hash('sha256', '[{"id":1}]')],
        'note' => null,
        'is_encrypted' => true,
    ];
}

it('validates and encodes typed manifests without changing JSON bytes', function (): void {
    $fields = validBackupManifestFields();
    $dto = BackupManifestData::fromArray($fields);

    expect($dto->includesMedia)->toBeFalse()
        ->and($dto->createdBy)->toBe($fields['created_by'])
        ->and($dto->toArray())->toBe($fields)
        ->and((new ManifestJson)->encode($dto))->toBe(
            json_encode($fields, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
});

it('preserves optional field presence and order', function (): void {
    $minimum = ['stats' => [], 'version' => '1.0.0', 'checksums' => []];

    expect(BackupManifestData::fromArray($minimum)->toArray())->toBe($minimum);
});

it('rejects an invalid manifest', function (array $invalid): void {
    expect(fn () => BackupManifestData::fromArray($invalid))->toThrow(InvalidManifestException::class);
})->with(function (): array {
    $fields = validBackupManifestFields();

    return [
        'empty' => [[]],
        'missing required maps' => [['version' => '1.0.0']],
        'incomplete version' => [[...$fields, 'version' => '1']],
        'array version' => [[...$fields, 'version' => ['1.0.0']]],
        'negative count' => [[...$fields, 'stats' => ['items' => -1]]],
        'numeric-string count' => [[...$fields, 'stats' => ['items' => '1']]],
        'unkeyed count' => [[...$fields, 'stats' => [1]]],
        'null stats' => [[...$fields, 'stats' => null]],
        'invalid digest' => [[...$fields, 'checksums' => ['data/items.json' => 'not-a-sha256']]],
        'unkeyed digest' => [[...$fields, 'checksums' => [hash('sha256', '[]')]]],
        'empty digest key' => [[...$fields, 'checksums' => ['' => hash('sha256', '[]')]]],
        'integer media flag' => [[...$fields, 'includes_media' => 0]],
        'string encryption flag' => [[...$fields, 'is_encrypted' => 'true']],
        'array author email' => [[...$fields, 'created_by' => ['email' => ['test@example.invalid']]]],
        'boolean author id' => [[...$fields, 'created_by' => ['id' => false]]],
        'null creation date' => [[...$fields, 'created_at' => null]],
        'blank environment' => [[...$fields, 'environment' => ' ']],
        'boolean note' => [[...$fields, 'note' => true]],
        'unknown field' => [[...$fields, 'unexpected' => []]],
    ];
});

it('rejects raw arrays at the encoder boundary', function (): void {
    expect(fn () => (new ManifestJson)->encode(validBackupManifestFields()))->toThrow(TypeError::class);
});
