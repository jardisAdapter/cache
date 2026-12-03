<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Exception;

use Psr\SimpleCache\CacheException;
use RuntimeException;

/**
 * The PDO driver of a CacheDatabase connection is none of pgsql, mysql, sqlite.
 *
 * Not a PDOException on purpose: the graceful degradation of CacheDatabase catches
 * PDOException only, so this configuration error reaches the caller.
 */
class UnsupportedDatabaseDriverException extends RuntimeException implements CacheException
{
}
