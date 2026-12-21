<?php

namespace Skrynya\Laravel\BackupRestore\Manifest;

use JsonException;
use SensitiveParameter;

final class ManifestJson
{
    /**
     * @throws JsonException
     */
    public function encode(#[SensitiveParameter] BackupManifestData $manifest): string
    {
        return json_encode($manifest->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
