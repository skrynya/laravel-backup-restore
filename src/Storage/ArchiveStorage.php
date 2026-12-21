<?php

namespace Skrynya\Laravel\BackupRestore\Storage;

use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;

final class ArchiveStorage
{
    /**
     * Stream a completed local archive to the selected disk.
     * The caller owns the temporary file and chooses a private disk and key.
     * The backend controls the visibility and atomicity of the write.
     *
     * @return array{key:string,size_bytes:int}
     */
    public function store(Filesystem $disk, string $key, string $tempPath): array
    {
        $stream = @fopen($tempPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to read temporary backup.');
        }

        try {
            $size = fstat($stream)['size'] ?? 0;
            $stored = $disk->put($key, $stream);
        } finally {
            fclose($stream);
        }

        if (! $stored) {
            throw new RuntimeException('Unable to store backup archive.');
        }

        return ['key' => $key, 'size_bytes' => $size];
    }
}
