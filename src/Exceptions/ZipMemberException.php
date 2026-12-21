<?php

namespace Skrynya\Laravel\BackupRestore\Exceptions;

use InvalidArgumentException;
use Throwable;

final class ZipMemberException extends InvalidArgumentException
{
    public function __construct(
        public readonly string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct($reason, previous: $previous);
    }
}
