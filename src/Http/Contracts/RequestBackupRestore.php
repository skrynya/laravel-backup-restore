<?php

namespace Skrynya\Laravel\BackupRestore\Http\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface RequestBackupRestore
{
    /**
     * Accept the request into a durable workflow and return its operation UUID.
     * Resolve the archive in the actor's authorized scope. Never restore inline
     * from HTTP, or skip application-level preflight and maintenance guards.
     */
    public function request(Authenticatable $actor, string $archiveId): string;
}
