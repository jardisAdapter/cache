<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Data;

use Closure;

/**
 * Dialect-specific building blocks of the database cache layer.
 *
 * Built once per CacheDatabase by SelectDialectStrategy; CacheDatabase only reads it.
 */
final readonly class DialectCapabilities
{
    /**
     * @param string $upsertSql Inserts or replaces one cache entry (binds :key, :value, :expires_at)
     * @param Closure(string): bool $accepts
     *        Tells whether the database stores the encoded value unchanged; false means
     *        set() must not write it
     */
    public function __construct(
        public string $upsertSql,
        public Closure $accepts,
    ) {
    }
}
