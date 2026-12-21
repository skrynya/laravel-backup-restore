<?php

declare(strict_types=1);

use Skrynya\Laravel\BackupRestore\Datasets\DatasetRegistry;

it('keeps dataset order and nulls configured columns', function (): void {
    $registry = new DatasetRegistry([
        'z_parent' => [],
        'a_child' => ['except' => ['token', 'expired_token']],
    ]);
    expect($registry->tables())->toBe(['z_parent', 'a_child']);
    expect($registry->exceptColumns('z_parent'))->toBe([]);
    expect($registry->exceptColumns('a_child'))->toBe(['token', 'expired_token']);
    expect($registry->redact('a_child', ['id' => 1, 'token' => 'synthetic']))->toBe(['id' => 1, 'token' => null, 'expired_token' => null]);
    expect((new DatasetRegistry([]))->tables())->toBe([]);
    expect(fn () => $registry->redact('unlisted', ['id' => 1]))->toThrow(InvalidArgumentException::class);
});

it('rejects invalid dataset definitions', function (array $definition): void {
    expect(fn () => new DatasetRegistry($definition))->toThrow(InvalidArgumentException::class);
})->with([
    'list instead of map' => [['parent']],
    'null table definition' => [['parent' => null]],
    'unknown table option' => [['parent' => ['exclude' => ['token']]]],
    'null exclusions' => [['parent' => ['except' => null]]],
    'map instead of list' => [['parent' => ['except' => ['a' => 'token']]]],
    'non-string column' => [['parent' => ['except' => [42]]]],
]);
