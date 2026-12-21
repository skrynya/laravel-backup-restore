<?php

namespace Skrynya\Laravel\BackupRestore\Json;

use RuntimeException;
use SensitiveParameter;

final class JsonTableWriter
{
    /**
     * Write one JSON array from already normalized rows.
     * The caller owns the stream and must discard output after any failure.
     *
     * @param  resource  $stream
     * @param  iterable<array<string,mixed>>  $rows
     * @return array{row_count:int,sha256:string}
     */
    public function write(mixed $stream, #[SensitiveParameter] iterable $rows): array
    {
        $digest = hash_init('sha256');
        $count = 0;

        $this->writeFully($stream, '[');
        hash_update($digest, '[');

        foreach ($rows as $row) {
            $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($count > 0) {
                $this->writeFully($stream, ',');
                hash_update($digest, ',');
            }
            $this->writeFully($stream, $json);
            hash_update($digest, $json);
            $count++;
        }

        $this->writeFully($stream, ']');
        hash_update($digest, ']');

        if (! fflush($stream)) {
            throw new RuntimeException('Unable to flush temporary backup data.');
        }

        return ['row_count' => $count, 'sha256' => hash_final($digest)];
    }

    /** @param resource $stream */
    private function writeFully(mixed $stream, #[SensitiveParameter] string $bytes): void
    {
        $length = strlen($bytes);
        $written = 0;

        while ($written < $length) {
            $count = fwrite($stream, substr($bytes, $written));
            if ($count === false || $count === 0) {
                throw new RuntimeException('Unable to write temporary backup data.');
            }
            $written += $count;
        }
    }
}
