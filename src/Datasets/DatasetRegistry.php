<?php

namespace Skrynya\Laravel\BackupRestore\Datasets;

use InvalidArgumentException;
use SensitiveParameter;

final class DatasetRegistry
{
    /**
     * The caller specifies the allowlist in dependency order. The package does
     * not discover tables or infer dependencies from the database.
     *
     * @param  array<string,array{except?:list<string>}>  $datasets
     */
    public function __construct(private readonly array $datasets)
    {
        foreach ($datasets as $table => $options) {
            if (! self::isIdentifier($table) || ! is_array($options)
                || array_diff_key($options, ['except' => true]) !== []) {
                throw new InvalidArgumentException('Invalid backup_import.datasets table definition.');
            }
            $columns = array_key_exists('except', $options) ? $options['except'] : [];
            if (! is_array($columns) || ! array_is_list($columns)) {
                throw new InvalidArgumentException('Dataset except must be a list of column names.');
            }
            foreach ($columns as $column) {
                if (! self::isIdentifier($column)) {
                    throw new InvalidArgumentException('Dataset except contains an invalid column name.');
                }
            }
        }
    }

    /** @return list<string> */
    public function tables(): array
    {
        return array_keys($this->datasets);
    }

    /** @return list<string> */
    public function exceptColumns(string $table): array
    {
        if (! array_key_exists($table, $this->datasets)) {
            throw new InvalidArgumentException('The table is not registered for backup.');
        }

        return $this->datasets[$table]['except'] ?? [];
    }

    /**
     * Replace configured columns with null, including those absent from the row.
     * This preserves the native export's null semantics rather than dropping keys.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    public function redact(string $table, #[SensitiveParameter] array $row): array
    {
        return self::redactColumns($row, $this->exceptColumns($table));
    }

    /**
     * For hot paths, resolve the allowlisted columns once per table.
     *
     * @param  array<string,mixed>  $row
     * @param  list<string>  $columns  Previously validated registry columns.
     * @return array<string,mixed>
     */
    public static function redactColumns(#[SensitiveParameter] array $row, array $columns): array
    {
        foreach ($columns as $column) {
            $row[$column] = null;
        }

        return $row;
    }

    private static function isIdentifier(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1;
    }
}
