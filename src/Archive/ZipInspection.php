<?php

namespace Skrynya\Laravel\BackupRestore\Archive;

use ErrorException;
use Skrynya\Laravel\BackupRestore\Exceptions\ZipMemberException;
use ZipArchive;

final class ZipInspection
{
    /** Use the same name encoding as the ZIP lookup methods. */
    public function hasDuplicateNames(ZipArchive $zip): bool
    {
        $seen = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if ($name === false) {
                continue;
            }
            if (isset($seen[$name])) {
                return true;
            }
            $seen[$name] = true;
        }

        return false;
    }

    /**
     * Materialize a small member only after the caller has applied its archive-wide
     * rules. A required per-member cap prevents allocating unbounded strings.
     */
    public function readExact(ZipArchive $zip, int $index, int $declaredBytes, int $maxBytes): string
    {
        if ($declaredBytes < 0 || $declaredBytes >= PHP_INT_MAX || $declaredBytes > $maxBytes) {
            throw new ZipMemberException('size_out_of_bounds');
        }

        try {
            $stream = @$zip->getStreamIndex($index);
        } catch (ErrorException $exception) {
            throw new ZipMemberException('unreadable', $exception);
        }
        if (! is_resource($stream)) {
            throw new ZipMemberException('unreadable');
        }

        try {
            $content = @stream_get_contents($stream, $declaredBytes + 1);
            if ($content === false || strlen($content) !== $declaredBytes || ! feof($stream)) {
                throw new ZipMemberException('corrupted');
            }

            return $content;
        } catch (ErrorException $exception) {
            throw new ZipMemberException('corrupted', $exception);
        } finally {
            @fclose($stream);
        }
    }

    /**
     * Compare a member's SHA-256 without materializing it; the caller owns the ZIP.
     * The optional cap applies to ZIP metadata, not to bytes consumed by the stream.
     * Use readExact() instead for a hard bounded read.
     */
    public function sha256Matches(ZipArchive $zip, string $name, string $expected, ?int $maxBytes = null): bool
    {
        $stat = $zip->statName($name);
        $size = $stat['size'] ?? null;
        if (! is_int($size) || $size < 0 || ($maxBytes !== null && $size > $maxBytes)) {
            return false;
        }

        $stream = false;
        try {
            $stream = $zip->getStreamIndex($stat['index']);
            if ($stream === false) {
                return false;
            }

            $context = hash_init('sha256');
            $bytes = hash_update_stream($context, $stream);

            return $bytes === $size && hash_final($context) === $expected;
        } catch (ErrorException) {
            return false;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
