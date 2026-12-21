<?php

namespace Skrynya\Laravel\BackupRestore\Http;

use Illuminate\Routing\Router;
use Skrynya\Laravel\BackupRestore\Http\Controllers\BackupArchiveController;

final class BackupApiRoutes
{
    public const string CREATE = 'backup-import.create';

    public const string RESTORE = 'backup-import.restore';

    /** Register inside the host application's API, authentication and throttle groups. */
    public static function register(Router $router): void
    {
        $router->prefix('backup-import')->name('backup-import.')->group(static function (Router $router): void {
            $router->post('archives', [BackupArchiveController::class, 'store'])->name('archives.store');
            $router->post('archives/{archiveId}/restore', [BackupArchiveController::class, 'restore'])
                ->whereUuid('archiveId')->name('archives.restore');
        });
    }
}
