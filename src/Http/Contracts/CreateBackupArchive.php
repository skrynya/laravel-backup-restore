<?php

namespace Skrynya\Laravel\BackupRestore\Http\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface CreateBackupArchive
{
    /** Create and store a private archive, then return its application-owned UUID. */
    public function create(Authenticatable $actor): string;
}
