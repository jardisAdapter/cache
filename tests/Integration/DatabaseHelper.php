<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Tests\Integration;

use PDO;

/**
 * Helper class for database setup in tests.
 */
class DatabaseHelper
{
    /**
     * Create an in-memory SQLite database with cache table.
     *
     * @return PDO
     */
    public static function createSqliteDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Create cache table
        $pdo->exec('
            CREATE TABLE IF NOT EXISTS cache (
                cache_key TEXT PRIMARY KEY,
                cache_value TEXT NOT NULL,
                expires_at INTEGER
            )
        ');

        // Create index for efficient expiration cleanup
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cache_expires_at ON cache(expires_at)');

        return $pdo;
    }

    /**
     * Open a connection to one of the test databases, without creating any table.
     *
     * 'pgsql' and 'mariadb' are the services of support/docker-compose.yml (make start);
     * the connection data comes from the phpcli environment. A server that cannot be
     * reached throws — a database test is never skipped silently.
     *
     * @param string $database 'pgsql', 'mariadb' or 'sqlite' (in-memory)
     */
    public static function connect(string $database): PDO
    {
        $env = static fn (string $key, string $default): string => getenv($key) ?: $default;

        $pdo = match ($database) {
            'pgsql' => new PDO(
                sprintf(
                    'pgsql:host=%s;port=5432;dbname=%s',
                    $env('POSTGRES_HOST', 'postgres'),
                    $env('POSTGRES_DB', 'cache')
                ),
                $env('POSTGRES_USER', 'cache'),
                $env('POSTGRES_PASSWORD', 'cache')
            ),
            'mariadb' => new PDO(
                sprintf(
                    'mysql:host=%s;port=3306;dbname=%s;charset=utf8mb4',
                    $env('MARIADB_HOST', 'mariadb'),
                    $env('MARIADB_DATABASE', 'cache')
                ),
                $env('MARIADB_USER', 'cache'),
                $env('MARIADB_PASSWORD', 'cache')
            ),
            'sqlite' => new PDO('sqlite::memory:'),
            default => throw new \InvalidArgumentException("Unknown test database '{$database}'"),
        };
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    /**
     * Path of the shipped schema file for a test database (resources/sql/<driver>.sql).
     */
    public static function schemaFile(string $database): string
    {
        $driver = $database === 'mariadb' ? 'mysql' : $database;

        return dirname(__DIR__, 2) . '/resources/sql/' . $driver . '.sql';
    }

    /**
     * Run a schema file statement by statement, so an error in any statement throws.
     *
     * Comment lines (starting with "--") are dropped; statements end with ";". The split is
     * plain text, so the shipped files carry no ";" inside a statement or a comment.
     */
    public static function applySchemaFile(PDO $pdo, string $file): void
    {
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new \RuntimeException("Cannot read schema file {$file}");
        }

        $lines = array_filter(
            explode("\n", $sql),
            static fn (string $line): bool => !str_starts_with(ltrim($line), '--')
        );

        foreach (explode(';', implode("\n", $lines)) as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }
    }

    /**
     * Connect to a test database and (re)create the default cache table from the shipped
     * schema file, emptied.
     */
    public static function createCacheDatabase(string $database): PDO
    {
        $pdo = self::connect($database);
        self::applySchemaFile($pdo, self::schemaFile($database));
        $pdo->exec('DELETE FROM cache');

        return $pdo;
    }
}
