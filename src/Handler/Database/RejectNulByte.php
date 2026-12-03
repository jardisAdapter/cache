<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Handler\Database;

/**
 * Rejects an encoded cache value that contains a NUL byte.
 *
 * PostgreSQL TEXT cannot hold a NUL byte, and pdo_pgsql cuts the bound value at the first
 * one without reporting an error; storing such a value would silently corrupt it.
 */
final class RejectNulByte
{
    /**
     * @return bool true if the encoded value is acceptable, false if it contains a NUL byte
     */
    public function __invoke(string $encodedValue): bool
    {
        return !str_contains($encodedValue, "\0");
    }
}
