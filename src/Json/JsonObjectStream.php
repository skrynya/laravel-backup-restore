<?php

namespace Skrynya\Laravel\BackupRestore\Json;

use Closure;
use Generator;
use InvalidArgumentException;
use JsonException;
use Throwable;

/** A bounded stream over one archive table, not an archive/restore policy. */
final class JsonObjectStream
{
    public const string INVALID = 'Invalid streamed backup table data.';

    private const int CHUNK_BYTES = 32_768;

    private const int DEFAULT_ROW_BYTES = 2 * 1024 * 1024;

    private const int DEFAULT_ROW_TOKENS = 16_384;

    private const int DEFAULT_DEPTH = 512;

    private string $buffer = '';

    private int $offset = 0;

    private int $bytesRead = 0;

    /** @param resource $stream The caller retains ownership of the stream. */
    private function __construct(
        private mixed $stream,
        private readonly int $declaredBytes,
        int $maxBytes,
        private readonly int $maxRowBytes,
        private readonly int $maxDepth,
        private readonly int $maxRowTokens,
        private readonly ?Closure $decodeRow = null,
        private ?int $remainingTokens = null,
    ) {
        if (! is_resource($stream) || get_resource_type($stream) !== 'stream'
            || $declaredBytes < 0 || $declaredBytes > $maxBytes || $maxRowBytes < 2
            || $maxDepth < 2 || $maxDepth > self::DEFAULT_DEPTH || $maxRowTokens < 2
            || ($remainingTokens !== null && $remainingTokens < 0)) {
            self::invalid();
        }
    }

    /**
     * Yield original decoded rows in order. Exhaust the generator to verify
     * the closing array and exact end-of-stream, before relying on any rows.
     *
     * @param  resource  $stream
     * @param  array<string,true>  $distinctKeys
     * @return Generator<int,array<string,mixed>>
     */
    public static function rows(
        mixed $stream,
        int $declaredBytes,
        int $maxBytes,
        int $maxRowBytes = self::DEFAULT_ROW_BYTES,
        int $maxDepth = self::DEFAULT_DEPTH,
        int $maxRowTokens = self::DEFAULT_ROW_TOKENS,
        array $distinctKeys = [],
        bool $project = false,
    ): Generator {
        yield from (new self($stream, $declaredBytes, $maxBytes, $maxRowBytes, $maxDepth, $maxRowTokens))->scan($distinctKeys, $project);
    }

    /**
     * Read one JSON object, refusing repeated selected top-level keys even
     * when they are spelled with escapes. The caller owns the stream.
     *
     * @param  resource  $stream
     * @param  array<string,true>  $distinctKeys
     * @return array<string,mixed>
     */
    public static function documentObject(mixed $stream, int $declaredBytes, array $distinctKeys): array
    {
        $rowLimit = max(2, $declaredBytes);
        $reader = new self($stream, $declaredBytes, $declaredBytes, $rowLimit, self::DEFAULT_DEPTH, $rowLimit);
        if ($reader->nonWhitespace() !== '{') {
            self::invalid();
        }

        $row = $reader->row($distinctKeys, project: false, maxKeyBytes: self::maxKeyBytes($distinctKeys));
        if ($reader->nonWhitespace() !== null) {
            self::invalid();
        }

        return $row;
    }

    /** @param resource $stream Only a lead; full validation must follow. */
    public static function beginsWithRow(mixed $stream, int $declaredBytes): bool
    {
        $reader = new self($stream, $declaredBytes, $declaredBytes, self::DEFAULT_ROW_BYTES, self::DEFAULT_DEPTH, self::DEFAULT_ROW_TOKENS);
        if ($reader->nonWhitespace() !== '[') {
            self::invalid();
        }

        return match ($reader->nonWhitespace()) {
            '{' => true,
            ']' => false,
            default => self::invalid(),
        };
    }

    /**
     * Pass each framed object to a caller-owned decoder when raw JSON matters.
     *
     * The decoder is responsible for validating JSON grammar and its own semantics.
     * Exhaust the generator to verify framing and the exact declared length.
     * The total structural-token budget excludes each opening object delimiter.
     *
     * @param  resource  $stream
     * @param  Closure(string): array<string,mixed>  $decodeRow
     * @return Generator<int,array<string,mixed>>
     */
    public static function rowsWithDecoder(
        mixed $stream,
        int $declaredBytes,
        int $maxBytes,
        Closure $decodeRow,
        int $maxTotalTokens,
        int $maxRowBytes = self::DEFAULT_ROW_BYTES,
        int $maxDepth = self::DEFAULT_DEPTH,
        int $maxRowTokens = self::DEFAULT_ROW_TOKENS,
    ): Generator {
        yield from (new self($stream, $declaredBytes, $maxBytes, $maxRowBytes, $maxDepth, $maxRowTokens, $decodeRow, $maxTotalTokens))->scan([]);
    }

    /**
     * @param  array<string,true>  $distinctKeys
     * @return Generator<int,array<string,mixed>>
     */
    private function scan(array $distinctKeys, bool $project = false): Generator
    {
        if ($this->nonWhitespace() !== '[') {
            self::invalid();
        }
        $maxKeyBytes = self::maxKeyBytes($distinctKeys);
        $next = $this->nonWhitespace();
        if ($next !== ']') {
            while ($next === '{') {
                yield $this->row($distinctKeys, $project, $maxKeyBytes);
                $next = $this->nonWhitespace();
                if ($next !== ',') {
                    break;
                }
                $next = $this->nonWhitespace();
                if ($next !== '{') {
                    self::invalid();
                }
            }
        }
        if ($next !== ']' || $this->nonWhitespace() !== null) {
            self::invalid();
        }
    }

    /** @param array<string,true> $distinctKeys */
    private function row(array $distinctKeys, bool $project, int $maxKeyBytes): array
    {
        $text = '{';
        $stack = ['}'];
        $tokens = 1;
        $quoted = $escaped = false;
        $expectsKey = true;
        $keyStart = null;
        $seen = [];

        while ($stack !== []) {
            if ($quoted && ! $escaped) {
                // Most archive strings are plain runs. Retain only this row,
                // and leave UTF-8/escape/JSON grammar validation to PHP.
                $run = strcspn($this->buffer, '"\\', $this->offset);
                if (strlen($text) + $run > $this->maxRowBytes) {
                    self::invalid();
                }
                if ($run !== 0) {
                    $text .= substr($this->buffer, $this->offset, $run);
                    $this->offset += $run;
                }
            }

            $char = $this->take();
            if ($char === null || strlen($text) >= $this->maxRowBytes) {
                self::invalid();
            }
            $text .= $char;

            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quoted = false;
                    if ($keyStart !== null) {
                        $this->rememberKey($text, $keyStart, $distinctKeys, $seen, $maxKeyBytes);
                        $keyStart = null;
                    }
                }

                continue;
            }

            if (str_contains('{}[],:"', $char)) {
                if (++$tokens > $this->maxRowTokens || ($this->remainingTokens !== null && --$this->remainingTokens < 0)) {
                    self::invalid();
                }
            }

            if ($char === '{' || $char === '[') {
                $stack[] = $char === '{' ? '}' : ']';
                if (count($stack) >= $this->maxDepth) {
                    self::invalid();
                }
            } elseif ($char === '}' || $char === ']') {
                if (array_pop($stack) !== $char) {
                    self::invalid();
                }
            } elseif ($char === '"') {
                $quoted = true;
                if ($expectsKey && count($stack) === 1) {
                    $expectsKey = false;
                    if ($distinctKeys !== []) {
                        $keyStart = strlen($text) - 1;
                    }
                }
            } elseif ($char === ',' && count($stack) === 1) {
                $expectsKey = true;
            }
        }

        $row = $this->decodeRow === null ? self::decode($text, $this->maxDepth) : ($this->decodeRow)($text);
        if (! is_array($row) || array_is_list($row)) {
            self::invalid();
        }

        // Only return fields requested by the caller when projecting.
        return $project ? array_intersect_key($row, $distinctKeys) : $row;
    }

    /** @param array<string,true> $distinctKeys */
    private static function maxKeyBytes(array $distinctKeys): int
    {
        return $distinctKeys === [] ? 0 : max(array_map(strlen(...), array_keys($distinctKeys))) * 6 + 2;
    }

    /** @param array<string,true> $distinctKeys */
    private function rememberKey(string $text, int $start, array $distinctKeys, array &$seen, int $maxKeyBytes): void
    {
        // Each selected ASCII key byte may be a six-byte unicode escape.
        // Other keys keep legacy decoding.
        if (strlen($text) - $start > $maxKeyBytes) {
            return;
        }
        $key = self::decode(substr($text, $start), 2);
        if (! is_string($key) || ! isset($distinctKeys[$key])) {
            return;
        }
        if (isset($seen[$key])) {
            self::invalid();
        }
        $seen[$key] = true;
    }

    private function nonWhitespace(): ?string
    {
        do {
            $this->offset += strspn($this->buffer, " \n\r\t", $this->offset);
            $char = $this->take();
        } while ($char !== null && str_contains(" \n\r\t", $char));

        return $char;
    }

    private function take(): ?string
    {
        if ($this->offset === strlen($this->buffer)) {
            $remaining = $this->declaredBytes - $this->bytesRead;
            try {
                // Read a single sentinel byte past the declared end so a
                // misreported or truncated member never qualifies as valid.
                $next = @fread($this->stream, $remaining === 0 ? 1 : min($remaining, self::CHUNK_BYTES));
                $eof = feof($this->stream);
            } catch (Throwable) {
                self::invalid();
            }
            if ($remaining === 0) {
                return $next === '' && $eof ? null : self::invalid();
            }
            if (! is_string($next) || $next === '' || strlen($next) > $remaining) {
                self::invalid();
            }
            $this->buffer = $next;
            $this->offset = 0;
            $this->bytesRead += strlen($next);
        }

        return $this->buffer[$this->offset++];
    }

    private static function decode(string $json, int $depth): mixed
    {
        try {
            return json_decode($json, true, $depth, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::invalid();
        }
    }

    private static function invalid(): never
    {
        throw new InvalidArgumentException(self::INVALID);
    }
}
