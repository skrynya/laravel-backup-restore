<?php

namespace Skrynya\Laravel\BackupRestore\Archive;

use ErrorException;
use Generator;
use InvalidArgumentException;
use Skrynya\Laravel\BackupRestore\Exceptions\ZipMemberException;
use Skrynya\Laravel\BackupRestore\Json\JsonObjectStream;
use ZipArchive;

final class ZipMemberReader
{
    /**
     * Read a named table member of an already open ZIP. A missing member
     * yields no rows; the application decides which members are required.
     *
     * Exhaust the iterator to validate exact byte length and end of stream.
     * The caller owns the ZIP and enforces archive policy before reading.
     * This native-compatible method adds no new per-table or row cap.
     *
     * @param  array<string,true>  $distinctKeys
     * @return Generator<int,array<string,mixed>>
     */
    public function objectRows(ZipArchive $zip, string $entry, array $distinctKeys = []): Generator
    {
        $stat = $zip->statName($entry);
        if ($stat === false) {
            return;
        }

        $bytes = $stat['size'] ?? null;
        if ($bytes === 0) {
            throw new ZipMemberException('empty');
        }
        if (! is_int($bytes) || $bytes < 0 || ! is_int($stat['index'] ?? null)) {
            throw new ZipMemberException('unreadable');
        }

        try {
            $stream = @$zip->getStreamIndex($stat['index']);
        } catch (ErrorException $exception) {
            throw new ZipMemberException('unreadable', $exception);
        }
        if (! is_resource($stream)) {
            throw new ZipMemberException('unreadable');
        }

        try {
            $rowLimit = max(2, $bytes);

            // The enclosing array has already consumed one JSON depth level.
            yield from JsonObjectStream::rows($stream, $bytes, $bytes, $rowLimit, 511, $rowLimit, $distinctKeys);
        } catch (InvalidArgumentException $exception) {
            throw new ZipMemberException('corrupted', $exception);
        } finally {
            fclose($stream);
        }
    }
}
