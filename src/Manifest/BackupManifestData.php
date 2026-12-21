<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Manifest;

use SensitiveParameter;
use Skrynya\Laravel\BackupRestore\Exceptions\InvalidManifestException;

final readonly class BackupManifestData
{
    private const array FIELDS = [
        'version' => true,
        'app_version' => true,
        'created_at' => true,
        'created_by' => true,
        'environment' => true,
        'includes_media' => true,
        'stats' => true,
        'checksums' => true,
        'note' => true,
        'is_encrypted' => true,
    ];

    /**
     * @param  array{id?:int|string,name?:string,email?:string}|null  $createdBy
     * @param  array<string,int>  $stats
     * @param  array<string,string>  $checksums
     * @param  list<string>  $fieldOrder
     */
    private function __construct(
        public string $version,
        public ?string $appVersion,
        public ?string $createdAt,
        public ?array $createdBy,
        public ?string $environment,
        public ?bool $includesMedia,
        public array $stats,
        public array $checksums,
        public ?string $note,
        public ?bool $isEncrypted,
        private array $fieldOrder,
    ) {}

    /**
     * Validate a new archive manifest. Profile/version support remains an application decision.
     *
     * @param  array<string,mixed>  $fields
     */
    public static function fromArray(#[SensitiveParameter] array $fields): self
    {
        if (array_diff_key($fields, self::FIELDS) !== []) {
            self::invalid('field names');
        }
        foreach (['version', 'stats', 'checksums'] as $field) {
            if (! array_key_exists($field, $fields)) {
                self::invalid($field);
            }
        }

        $version = $fields['version'];
        if (! is_string($version) || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version) !== 1) {
            self::invalid('version');
        }

        return new self(
            $version,
            self::optionalString($fields, 'app_version'),
            self::optionalString($fields, 'created_at'),
            self::author($fields['created_by'] ?? null),
            self::optionalString($fields, 'environment'),
            self::optionalBoolean($fields, 'includes_media'),
            self::stats($fields['stats']),
            self::checksums($fields['checksums']),
            self::optionalString($fields, 'note', nullable: true),
            self::optionalBoolean($fields, 'is_encrypted'),
            array_keys($fields),
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $fields = [
            'version' => $this->version,
            'app_version' => $this->appVersion,
            'created_at' => $this->createdAt,
            'created_by' => $this->createdBy,
            'environment' => $this->environment,
            'includes_media' => $this->includesMedia,
            'stats' => $this->stats,
            'checksums' => $this->checksums,
            'note' => $this->note,
            'is_encrypted' => $this->isEncrypted,
        ];
        $ordered = [];
        foreach ($this->fieldOrder as $name) {
            $ordered[$name] = $fields[$name];
        }

        return $ordered;
    }

    private static function optionalString(#[SensitiveParameter] array $fields, string $field, bool $nullable = false): ?string
    {
        if (! array_key_exists($field, $fields) || ($nullable && $fields[$field] === null)) {
            return null;
        }

        $value = $fields[$field];
        if (! is_string($value) || (! $nullable && trim($value) === '')) {
            self::invalid($field);
        }

        return $value;
    }

    private static function optionalBoolean(#[SensitiveParameter] array $fields, string $field): ?bool
    {
        if (! array_key_exists($field, $fields)) {
            return null;
        }
        if (! is_bool($fields[$field])) {
            self::invalid($field);
        }

        return $fields[$field];
    }

    /** @return array{id?:int|string,name?:string,email?:string}|null */
    private static function author(#[SensitiveParameter] mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value) || array_diff_key($value, ['id' => true, 'name' => true, 'email' => true]) !== []) {
            self::invalid('created_by');
        }
        foreach ($value as $key => $field) {
            if ($key === 'id' ? ! (is_int($field) || (is_string($field) && trim($field) !== '')) : ! is_string($field)) {
                self::invalid('created_by');
            }
        }

        return $value;
    }

    /** @return array<string,int> */
    private static function stats(#[SensitiveParameter] mixed $value): array
    {
        if (! is_array($value)) {
            self::invalid('stats');
        }
        foreach ($value as $key => $count) {
            if (! is_string($key) || trim($key) === '' || ! is_int($count) || $count < 0) {
                self::invalid('stats');
            }
        }

        return $value;
    }

    /** @return array<string,string> */
    private static function checksums(#[SensitiveParameter] mixed $value): array
    {
        if (! is_array($value)) {
            self::invalid('checksums');
        }
        foreach ($value as $key => $checksum) {
            if (! is_string($key) || trim($key) === '' || ! is_string($checksum)
                || preg_match('/\A[0-9a-f]{64}\z/', $checksum) !== 1) {
                self::invalid('checksums');
            }
        }

        return $value;
    }

    private static function invalid(string $field): never
    {
        throw new InvalidManifestException("Invalid backup manifest: {$field}.");
    }
}
