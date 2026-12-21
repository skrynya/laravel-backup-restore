<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Media;

use Closure;
use Skrynya\Laravel\BackupRestore\Archive\ZipArchiveBuilder;
use Skrynya\Laravel\BackupRestore\Encryption\EncryptedZipArchive;
use Skrynya\Laravel\BackupRestore\Exceptions\ZipMemberException;
use ZipArchive;

final class ArchiveMedia
{
    /**
     * The application selects authorized sources and creates the manifest.
     * Source callbacks return fresh readable blocking streams; this service closes them.
     * The caller owns the completed ZIP and must delete it after use.
     *
     * @param iterable<string, Closure():resource> $sources
     * @param Closure(ZipArchive, array<string, string>):void $populate
     */
    public function build(
        ZipArchiveBuilder|EncryptedZipArchive $builder,
        string $privateDirectory,
        iterable $sources,
        Closure $populate,
        int $maxBytes,
        int $maxFiles,
    ): string {
        if ($maxBytes < 0 || $maxFiles < 0) {
            throw new ZipMemberException('media_limit');
        }

        $files = [];
        try {
            return $builder->build($privateDirectory, function (ZipArchive $zip) use (
                $privateDirectory, $sources, $populate, $maxBytes, $maxFiles, &$files,
            ): void {
                $checksums = [];
                $remaining = $maxBytes;
                foreach ($sources as $name => $open) {
                    self::validateName($name);
                    if (isset($checksums[$name])) {
                        throw new ZipMemberException('duplicate_media');
                    }
                    if (count($checksums) >= $maxFiles) {
                        throw new ZipMemberException('media_limit');
                    }

                    $path = self::temporaryPath($privateDirectory);
                    $files[] = $path;
                    $input = $open();
                    if (! is_resource($input) || get_resource_type($input) !== 'stream') {
                        throw new ZipMemberException('unreadable_media');
                    }

                    try {
                        $output = @fopen($path, 'wb');
                        if ($output === false) {
                            throw new ZipMemberException('media_staging_failed');
                        }
                        try {
                            [$bytes, $checksum] = self::copy($input, $output, $remaining);
                            if (! @fflush($output)) {
                                throw new ZipMemberException('media_staging_failed');
                            }
                        } finally {
                            @fclose($output);
                        }
                    } finally {
                        @fclose($input);
                    }

                    if (! $zip->addFile($path, $name)) {
                        throw new ZipMemberException('media_archive_write_failed');
                    }
                    $remaining -= $bytes;
                    $checksums[$name] = $checksum;
                }

                $populate($zip, $checksums);
                // Keep the media namespace owned by this service. The callback may
                // only add other entries and must not mutate/close existing ones.
                $seen = [];
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $name = $zip->getNameIndex($index);
                    if (is_string($name) && str_starts_with($name, 'media/')) {
                        if (! isset($checksums[$name]) || isset($seen[$name])) {
                            throw new ZipMemberException('unexpected_media');
                        }
                        $seen[$name] = true;
                    }
                }
                if (count($seen) !== count($checksums)) {
                    throw new ZipMemberException('unexpected_media');
                }
            });
        } finally {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
    }

    /**
     * Stream one explicitly selected member into a private temporary file.
     * The consumer receives a rewound stream only after size and checksum
     * validation, and must not retain or close it. Never extracts ZIP paths.
     * Apply archive-wide duplicate checks, ownership and total limits first.
     *
     * @template T
     * @param Closure(resource):T $consume
     * @return T
     */
    public function withVerifiedMember(
        ZipArchive $zip,
        string $name,
        string $checksum,
        int $maxBytes,
        string $privateDirectory,
        Closure $consume,
    ): mixed {
        self::validateName($name);
        if (preg_match('/\A[0-9a-f]{64}\z/', $checksum) !== 1) {
            throw new ZipMemberException('invalid_media_checksum');
        }

        $entry = $zip->statName($name);
        if ($entry === false) {
            throw new ZipMemberException('unreadable_media');
        }
        $size = $entry['size'];
        if ($size < 0 || $size > $maxBytes) {
            throw new ZipMemberException('media_limit');
        }

        $path = self::temporaryPath($privateDirectory);
        try {
            $output = @fopen($path, 'w+b');
            if ($output === false) {
                throw new ZipMemberException('media_staging_failed');
            }

            try {
                $input = @$zip->getStreamIndex($entry['index']);
                if ($input === false) {
                    throw new ZipMemberException('unreadable_media');
                }
                try {
                    [$bytes, $actual] = self::copy($input, $output, $size);
                } finally {
                    @fclose($input);
                }

                if ($bytes !== $size || $actual !== $checksum) {
                    throw new ZipMemberException('invalid_media_checksum');
                }
                if (! rewind($output)) {
                    throw new ZipMemberException('media_staging_failed');
                }

                return $consume($output);
            } finally {
                @fclose($output);
            }
        } finally {
            @unlink($path);
        }
    }

    private static function validateName(mixed $name): void
    {
        if (! is_string($name) || strlen($name) > 1024
            || preg_match('~\Amedia/(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*\z~', $name) !== 1) {
            throw new ZipMemberException('invalid_media_name');
        }
    }

    private static function temporaryPath(string $privateDirectory): string
    {
        $directory = realpath($privateDirectory);
        if ($directory === false || ! is_dir($directory)) {
            throw new ZipMemberException('media_staging_failed');
        }

        $path = @tempnam($directory, 'backup-media-');
        if ($path === false) {
            throw new ZipMemberException('media_staging_failed');
        }
        if (dirname($path) !== $directory) {
            @unlink($path);

            throw new ZipMemberException('media_staging_failed');
        }

        return $path;
    }

    /**
     * @param resource $input
     * @param resource $output
     * @return array{int, string}
     */
    private static function copy($input, $output, int $limit): array
    {
        $hash = hash_init('sha256');
        $bytes = 0;
        while (! feof($input)) {
            $available = $limit - $bytes;
            if ($available < 0) {
                throw new ZipMemberException('media_limit');
            }

            $chunk = @fread($input, $available >= 65536 ? 65536 : $available + 1);
            if ($chunk === false || ($chunk === '' && ! feof($input))) {
                throw new ZipMemberException('unreadable_media');
            }
            $length = strlen($chunk);
            if ($length > $available) {
                throw new ZipMemberException('media_limit');
            }
            if ($length > 0 && @fwrite($output, $chunk) !== $length) {
                throw new ZipMemberException('media_staging_failed');
            }
            hash_update($hash, $chunk);
            $bytes += $length;
        }

        return [$bytes, hash_final($hash)];
    }
}
