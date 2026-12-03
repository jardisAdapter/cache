<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Data;

/**
 * SQL dialect of the database cache layer.
 *
 * The backing value is the PDO driver name, as reported by the PDO connection.
 * Mysql = MySQL/MariaDB (both report the PDO driver `mysql`).
 */
enum DatabaseDialect: string
{
    case Pgsql = 'pgsql';
    case Mysql = 'mysql';
    case Sqlite = 'sqlite';
}
