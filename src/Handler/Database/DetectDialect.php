<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Handler\Database;

use JardisAdapter\Cache\Data\DatabaseDialect;
use JardisAdapter\Cache\Exception\UnsupportedDatabaseDriverException;
use PDO;

/**
 * Determines the SQL dialect from the PDO driver.
 *
 * The only place in the package that asks PDO for its driver name.
 */
final class DetectDialect
{
    /**
     * @throws UnsupportedDatabaseDriverException if the PDO driver is not supported by CacheDatabase
     */
    public function __invoke(PDO $pdo): DatabaseDialect
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $dialect = is_string($driver) ? DatabaseDialect::tryFrom($driver) : null;

        if ($dialect === null) {
            $name = is_scalar($driver) ? (string) $driver : get_debug_type($driver);

            throw new UnsupportedDatabaseDriverException(
                "Unsupported PDO driver '{$name}' for CacheDatabase (supported: pgsql, mysql, sqlite)"
            );
        }

        return $dialect;
    }
}
