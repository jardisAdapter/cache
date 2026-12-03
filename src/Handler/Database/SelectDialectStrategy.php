<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Handler\Database;

use JardisAdapter\Cache\Data\DatabaseDialect;
use JardisAdapter\Cache\Data\DialectCapabilities;

/**
 * Selects the dialect-specific building blocks — the one branch over the dialect.
 *
 * - Upsert: PostgreSQL knows no REPLACE INTO and updates the row on a key conflict
 *   (`INSERT ... ON CONFLICT ... DO UPDATE`); MySQL/MariaDB and SQLite `REPLACE INTO`.
 *   Placeholders: :key, :value, :expires_at.
 * - Acceptance: PostgreSQL rejects an encoded value with a NUL byte (RejectNulByte);
 *   MySQL/MariaDB and SQLite accept every value.
 */
final class SelectDialectStrategy
{
    public function __construct(
        private readonly string $table,
        private readonly string $keyField,
        private readonly string $valueField,
        private readonly string $expiresAtField,
    ) {
    }

    public function __invoke(DatabaseDialect $dialect): DialectCapabilities
    {
        $insert = "{$this->table} ({$this->keyField}, {$this->valueField}, {$this->expiresAtField}) "
            . 'VALUES (:key, :value, :expires_at)';
        $acceptAll = static fn (string $encodedValue): bool => true;

        return match ($dialect) {
            DatabaseDialect::Pgsql => new DialectCapabilities(
                "INSERT INTO {$insert} ON CONFLICT ({$this->keyField}) DO UPDATE SET "
                    . "{$this->valueField} = EXCLUDED.{$this->valueField}, "
                    . "{$this->expiresAtField} = EXCLUDED.{$this->expiresAtField}",
                (new RejectNulByte())->__invoke(...),
            ),
            DatabaseDialect::Mysql, DatabaseDialect::Sqlite => new DialectCapabilities(
                "REPLACE INTO {$insert}",
                $acceptAll,
            ),
        };
    }
}
