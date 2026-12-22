# Laravel Backup / Restore

Laravel primitives for building and reading ZIP backups, with optional AES-256
encryption and media files. The package streams JSON and ZIP members, stages
new archives, and stores completed backups. The host application performs
database restores and manages permissions.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/skrynya/laravel-backup-restore.svg?style=flat-square)](https://packagist.org/packages/skrynya/laravel-backup-restore)
[![GitHub Tests Action Status](https://github.com/skrynya/laravel-backup-restore/actions/workflows/run-tests.yml/badge.svg)](https://github.com/skrynya/laravel-backup-restore/actions?query=workflow%3ATests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/skrynya/laravel-backup-restore.svg?style=flat-square)](https://packagist.org/packages/skrynya/laravel-backup-restore)

[Українська документація](README.uk.md)

## Requirements

- PHP 8.3 or later within the PHP 8 series, with `ext-zip` enabled.
- Laravel 13.0 or later within the Laravel 13 series.
- Composer 2 and access to the package repository.

## Install in a Laravel application

From the **consuming application's** root, run:

```bash
composer require skrynya/laravel-backup-restore
```

Use the package name declared in `composer.json`. If your Composer registry
does not already provide it, configure the package repository and any required
[Composer credentials][composer-auth] first.
## Publish and configure

```bash
php artisan vendor:publish --provider="Skrynya\Laravel\BackupRestore\BackupServiceProvider"
```

This creates `config/backup_import.php`. For example, to use a dedicated private
local disk:

```php
<?php

return [
    'storage' => [
        'disk' => env('BACKUP_IMPORT_DISK', 'backup_private'),
        'prefix' => env('BACKUP_IMPORT_PREFIX', 'backups'),
    ],
    'console' => [
        'enabled' => false,
    ],
    'export' => [],
    'import' => [
        'profiles' => [],
    ],
    'datasets' => [],
    'archive' => [
        'encryption_key' => env('BACKUP_IMPORT_ENCRYPTION_KEY'),
    ],
];
```

Add the corresponding entry to the `disks` array in your application's
`config/filesystems.php`:

```php
<?php

// Add this entry under the existing 'disks' key.
$disks = [
    'backup_private' => [
        'driver' => 'local',
        'root' => storage_path('app/private/archive-store'),
        'visibility' => 'private',
        'throw' => true,
    ],
];
```

The default disk name is `backup_private` and the default prefix is `backups`. Make sure
the selected disk and staging directory are writable by the application and
are not served from the public web root. Driver settings and credentials
belong in Laravel's filesystem configuration, not in `backup_import.php`.

The package publishes defaults, but **does not perform I/O from configuration
alone**. Your application reads `backup_import.storage.disk` and
`backup_import.storage.prefix` and passes the disk and key to the storage API.
The `export` and `import.profiles` sections are for application-defined settings.
The encryption service reads `archive.encryption_key`. `datasets` and `import.profiles` are each replaced
as a whole when supplied, including when explicitly set to an empty array.

Rebuild cached configuration after changing settings, during deployment (including
non-container deployments), and after rolling back to a previous release:

```bash
php artisan config:cache
```

## Choose tables to export

Set `datasets` in `config/backup_import.php`. Use an ordered map of table names
with parent tables before their dependent tables. For example, with a synthetic
catalog schema:

```php
<?php

return [
    'datasets' => [
        'categories' => [],
        'catalog_items' => ['except' => ['supplier_token']],
    ],
];
```

Inject `Skrynya\Laravel\BackupRestore\Datasets\DatasetRegistry` into your export service.
Use `tables()` to choose queries in the configured order and
`redact($table, $row)` before serializing a row. `except` writes `null` rather
than removing keys; validate that this is suitable for your restore schema.
Only include columns and tables you intend to export. An empty registry selects
no tables, and an unknown table is rejected when resolving its export rules.
The registry does not query the database or start exports.

## Use from your application

The following application service stores an **already completed** local ZIP. It
does not accept a client-supplied path or expose the archive publicly. Your
exporter owns the source file and should remove it after storing it or
handling a failure.

```php
<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Skrynya\Laravel\BackupRestore\Storage\ArchiveStorage;

final class BackupArchiveStore
{
    public function __construct(private ArchiveStorage $archives) {}

    /** @return array{key:string,size_bytes:int} */
    public function storeCompletedArchive(string $temporaryZipPath): array
    {
        $disk = Storage::disk(config('backup_import.storage.disk', 'backup_private'));
        $prefix = trim(config('backup_import.storage.prefix', 'backups'), '/');
        $name = Str::uuid().'.zip';
        $key = $prefix === '' ? $name : $prefix.'/'.$name;

        return $this->archives->store($disk, $key, $temporaryZipPath);
    }
}
```

For an export, use `JsonTableWriter` and `ManifestJson` to serialize your
application's data and `ZipArchiveBuilder` to stage the result. For an import,
use `ZipInspection` and `ZipMemberReader` inside your own authorized job,
command, or service. Keep archive version checks, dataset allowlists, backup
protection, restore authorization, and transaction boundaries in that service.

Installing the package does not add migrations, routes, scheduled backups, or a restore UI. Artisan commands are available through explicit configuration. The tested storage example uses a private local disk;
S3/R2 restore is not provided.

[composer-auth]: https://getcomposer.org/doc/articles/authentication-for-private-packages.md

## Artisan commands

To enable the four commands, set `backup_import.console.enabled` to `true`
in the published configuration and bind your application's implementation
of the console contract in a service provider:

```php
use Skrynya\Laravel\BackupRestore\Console\Contracts\BackupConsoleHandler;

// AppBackupConsoleHandler is your application's implementation.
$this->app->bind(BackupConsoleHandler::class, \App\Services\AppBackupConsoleHandler::class);
```

The commands are not registered by default. Enabling them without binding
the handler fails closed. No duplicate legacy command classes should be
registered under these names.

```bash
php artisan backup:create
php artisan backup:create --name=inventory.zip --no-media --note="Weekly backup"
php artisan backup:list
php artisan backup:restore inventory.zip
php artisan backup:restore inventory.zip --force --without-media
php artisan backup:clean --keep=10
php artisan backup:clean --keep=10 --force
```

The contract uses immutable DTOs under `Console\Data`:
`CreateBackupOptions`, `RestoreBackupOptions`, `ArchiveSummary`, and
`RestoreResult`. Implement `create()`, `list()`, `inspect()`, `restore()`,
and `clean()` using the package's archive primitives and the application's
own database/storage services. Creation returns a confirmed valid archive;
listing returns managed archive metadata; inspection validates the reference
and returns the typed manifest. Restore must revalidate the exact archive,
enforce transaction, maintenance, concurrency and snapshot policies and
report incomplete restoration as failure. The handler must enforce storage
scope, safe filenames and retention (including protecting in-use archives).
This is an operator CLI, not an authenticated HTTP restore handler.

Both creation and restoration accept `--with-private-photos` or
`--without-private-photos` for hosts with private media. The default is
the host policy; the flags are mutually exclusive. Restore additionally
accepts `--no-snapshot` and `--confirm-replicas-drained` as operator requests,
not as bypasses of host safety checks. Interactive restoration can select an
archive from the list. Restore and cleanup require confirmation (or explicit
`--force`); unattended restore also requires the archive reference. Retention
must be a positive integer. Use the configured server-side
`BACKUP_IMPORT_ENCRYPTION_KEY` rather than passing a secret on the command line.

A host may schedule `backup:create` and `backup:clean --keep=10 --force`
through Laravel's scheduler, with locks and retention appropriate to its
storage and backup policy. The package does not schedule anything by itself.
Command messages are translated via `backup-import::console` (en/uk) and can
be overridden in `lang/vendor/backup-import/{locale}/console.php`.

## Streaming contract

Use `Skrynya\Laravel\BackupRestore\Json\JsonObjectStream` for streamed JSON input.

The caller owns the stream and must exhaust any iterator to validate the whole
member, including the exact declared byte count and end of stream. Consumers
performing writes must validate before writes or keep them in a transaction until
validation completes. `beginsWithRow()` is a prefix check, not validation.
`rowsWithDecoder()` is for trusted application code whose custom decoder validates
the complete original JSON object before returning its decoded fields.

## ZIP and storage

`ZipMemberReader::objectRows()` reads a named member of a caller-owned ZIP.
It preserves native table semantics: missing members yield no rows, and
present empty, unreadable, and malformed members have distinct error codes on
`Skrynya\Laravel\BackupRestore\Exceptions\ZipMemberException`.
The parser does not decide which members are required; callers handling
untrusted archives apply and enforce their own limits before native reading.

`ArchiveStorage::store()` consumes a completed local file via stream and returns
the disk-relative key and byte size, not a local path. The application selects a
private disk and a new key, owns temp-file cleanup, and handles disk write errors.
The package does not promise atomicity, remote ZIP reading, or S3 restore support.

## Building archives

`Skrynya\Laravel\BackupRestore\Json\JsonTableWriter` streams already normalized rows
using the legacy JSON flags and
returns the row count and SHA-256 of the written bytes.
`Skrynya\Laravel\BackupRestore\Manifest\ManifestJson` accepts a
`Skrynya\Laravel\BackupRestore\Manifest\BackupManifestData` DTO, not a raw array:

```php
<?php

use Skrynya\Laravel\BackupRestore\Manifest\BackupManifestData;
use Skrynya\Laravel\BackupRestore\Manifest\ManifestJson;

$manifest = BackupManifestData::fromArray([
    'version' => '1.0.0',
    'stats' => ['items' => 0],
    'checksums' => ['data/items.json' => hash('sha256', '[]')],
    'includes_media' => false,
]);

$json = (new ManifestJson)->encode($manifest);
```

The DTO requires `version`, `stats`, and `checksums`, rejects unknown fields
and incorrect types, and validates nonnegative integer counts and lowercase
SHA-256 strings. Optional metadata retains its original field order and
presence. Invalid data fails before the archive is published.
The application retains field order, version selection, row normalization, and
the consistent database snapshot.

`ZipArchiveBuilder` owns the temporary ZIP lifecycle. The callback populates but
does not close or publish the archive. Keep source files passed to `addFile()`
readable until the build returns or throws: libzip reads them during finalization.
The application retains member layout and existing encryption, including
sensitive sidecars. Use a private staging
directory and don't publish until building and any application checks finish.

## Encrypt ZIP archives

Use `EncryptedZipArchive` for archives whose file members must be encrypted
with libzip AES-256. Set `BACKUP_IMPORT_ENCRYPTION_KEY` in your environment
or deployment secret store. The published `config/backup_import.php` reads it:

```php
'archive' => [
    'encryption_key' => env('BACKUP_IMPORT_ENCRYPTION_KEY'),
],
```

Use a strong, unique secret. You can generate one locally with
`php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`. Do not commit it, send it in
API requests, or print it in logs. Laravel's configuration cache contains the
resolved secret: build the cache at deployment time after injecting the key,
protect the cached file, and keep it out of image builds and version control.
Restart long-running workers after rotating the key. Keep the keys for
older backups in your secret store until those backups expire.

Inject `Skrynya\Laravel\BackupRestore\Encryption\EncryptedZipArchive` into
your exporter or resolve it from Laravel at runtime:

```php
<?php

use Skrynya\Laravel\BackupRestore\Encryption\EncryptedZipArchive;

$encrypted = app(EncryptedZipArchive::class);
$temporaryZip = $encrypted->build($privateStagingDirectory, $populate);
```

Provide the same file-populating callback as for `ZipArchiveBuilder`. It is
responsible for supplying a correct manifest (including the encryption flag
if your format uses one). Add files only, not explicit directory entries. The
service verifies the resulting ZIP members are encrypted before returning the
temporary path. It fails rather than returning a plain ZIP if the key is absent
or invalid, AES-256 is unavailable, or encryption fails. The application still
owns publication and cleanup. The plain `ZipArchiveBuilder` remains available
for callers who intentionally want unencrypted output; setting the key does not
change that builder or opt an existing API handler into encryption.

For reads, call `$encrypted->withArchive($path, $read)` with a callback that
reads and validates the required ZIP members. Opening the ZIP and setting a
key alone do not confirm it is correct; an invalid key fails when a member
is read. ZIP entry names are not encrypted. This service does not replace
application-level validation, archive access checks, or restore policy.

## Include media in backups

Use `Skrynya\Laravel\BackupRestore\Media\ArchiveMedia` to opt in. The
application explicitly selects the files the actor is allowed to export. Use
fresh blocking read streams (for example, from a Laravel filesystem disk),
and assign portable names under `media/`, preferably using opaque identifiers.
The package stages the files in your private local directory until ZIP
finalization, streams the contents, and calculates a SHA-256 checksum for each
file. Set byte and file-count limits and ensure there is space for both staging
files and the resulting ZIP.

```php
<?php

use Illuminate\Support\Facades\Storage;
use Skrynya\Laravel\BackupRestore\Encryption\EncryptedZipArchive;
use Skrynya\Laravel\BackupRestore\Media\ArchiveMedia;

$sources = [
    'media/items/photo.jpg' => fn () => Storage::disk('private')->readStream($authorizedPhotoKey),
];

$temporaryZip = app(ArchiveMedia::class)->build(
    app(EncryptedZipArchive::class), // Or ZipArchiveBuilder for a plain ZIP.
    $privateStagingDirectory,
    $sources,
    function (ZipArchive $zip, array $mediaChecksums) use ($writeManifestAndTables): void {
        $writeManifestAndTables($zip, $mediaChecksums);
    },
    maxBytes: 512 * 1024 * 1024,
    maxFiles: 1000,
);
```

The callback must add the database and manifest members without modifying the
media members. Record the media checksums and set `includes_media` according to
your manifest format. The package closes source streams and removes its staging
files even when the build fails; the application owns the returned ZIP.
To omit media, pass an empty iterable or use the original builder unchanged.

During restore, validate the manifest, archive-wide duplicate names, byte/file
budgets, and ownership before making any writes. For each expected member,
`ArchiveMedia::withVerifiedMember($zip, $name, $expectedSha256, $maxBytes,
$privateStagingDirectory, $consume)` hands your callback a temporary read
stream only after size and checksum validation. Open encrypted archives using
`EncryptedZipArchive::withArchive()` first. Use application-selected storage
keys; ZIP names are not extracted as filesystem paths. The application owns
destination writes, overwrite decisions, and recovery from partial writes.
Package HTTP routes and existing host applications do not include media until
their export and restore handlers explicitly opt in.

## Preflight primitives

`ZipInspection` checks duplicate member names, reads a length-checked member under
an explicit byte cap, and verifies a member checksum by streaming. Callers must
decide which members are required, set aggregate budgets, select supported ZIP
methods and archive versions, and map errors to the applicable restore profile.
A matching checksum establishes consistency with the provided manifest, not
authenticity or authorization to restore. The checksum helper’s optional size cap
checks metadata only; use the bounded read for profiles requiring a hard byte cap.


## Optional HTTP API

No API routes are registered automatically. To opt in, add the following to
your application's `routes/api.php` (with Laravel's normal `/api` prefix).
Use your application's configured authentication middleware; this example
assumes Laravel Sanctum is already installed and configured:

```php
<?php

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Skrynya\Laravel\BackupRestore\Http\BackupApiRoutes;

Route::middleware(['auth:sanctum', 'throttle:6,1'])
    ->group(static function (Router $router): void {
        BackupApiRoutes::register($router);
    });
```

Define **separate** Laravel Gate abilities:

- `backup-import.create`: receives the authenticated user; allow only
  operators who may export the selected inventory.
- `backup-import.restore`: receives the authenticated user and archive UUID;
  verify access to that specific archive as well as permission to restore.

Bind the application implementations in your service provider:

```php
<?php

// Inside the application service provider's register() method:
$this->app->bind(
    \Skrynya\Laravel\BackupRestore\Http\Contracts\CreateBackupArchive::class,
    \App\Backups\CreatePrivateArchive::class,
);
$this->app->bind(
    \Skrynya\Laravel\BackupRestore\Http\Contracts\RequestBackupRestore::class,
    \App\Backups\EnqueueApprovedRestore::class,
);
```

The `App\Backups` classes above are host application implementations, not
classes shipped by this package.

| Method and path | Success | Application responsibility |
| --- | --- | --- |
| `POST /api/backup-import/archives` | `201 {"archive_id":"<uuid>"}` | Create and store a private archive, then return its UUID. |
| `POST /api/backup-import/archives/{archiveId}/restore` | `202 {"operation_id":"<uuid>"}` | Resolve the archive in the actor's authorized scope and durably accept the request for an approved restore workflow. |

Send `Accept: application/json` with your authentication credentials. Both
endpoints accept no query parameters or body options (an empty JSON object is
fine). Only a stored archive UUID is accepted for restore, not an upload, URL,
or filesystem path. The restore response means **accepted**, not completed; any
operation status endpoint is owned by the application. Missing handler bindings
return `501` after authorization. If restore is CLI-only in your application,
leave its handler unbound or do not enable these routes. The package never
launches a DB restore itself. Binding a handler is a host policy decision. When
executing a queued restore, recheck the actor’s current authorization and its
access to that archive, and enforce preflight, maintenance, concurrency, and
audit policy. Use the host's CSRF protection for session-based authentication.

### API response translations

The package follows the active Laravel locale. It ships English (`en`) and
Ukrainian (`uk`) messages; missing translations use Laravel's configured
fallback and then English. If your API uses `Accept-Language`, have your
application's middleware select a supported locale before these routes run.

Controller-generated errors contain a stable `code` and a localized `message`,
for example:

```json
{
  "code": "authentication_required",
  "message": "Потрібно увійти в систему."
}
```

Override or add translations under
`lang/vendor/backup-import/{locale}/api.php` in the application, or in the same
relative directory under its custom Laravel language path. Return a PHP array
whose keys match the [package's English catalog](lang/en/api.php). Status codes
and successful response fields do not change with locale. Errors generated
before the controller (for example, authentication middleware or an unmatched
route) and exceptions from application handlers use the application's own
exception renderer and translations.

## Run the tests

From this package's root, install development dependencies and run Pest:

```bash
composer install
composer test
```

The suite uses synthetic ZIPs, a disposable local disk, and an isolated
Laravel application. It does not need an external Laravel project, database,
or cloud storage.
