<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shipped cache table files resources/sql/<driver>.sql, each run against its own
 * database: pgsql.sql on PostgreSQL, mysql.sql on MariaDB, sqlite.sql on SQLite in memory.
 */
class SchemaFilesTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function databases(): array
    {
        return ['pgsql' => ['pgsql'], 'mariadb' => ['mariadb'], 'sqlite' => ['sqlite']];
    }

    #[DataProvider('databases')]
    public function testSchemaFileRunsTwiceWithoutError(string $database): void
    {
        $pdo = $this->freshDatabase($database);

        DatabaseHelper::applySchemaFile($pdo, DatabaseHelper::schemaFile($database));
        DatabaseHelper::applySchemaFile($pdo, DatabaseHelper::schemaFile($database));

        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM cache')->fetchColumn());
    }

    #[DataProvider('databases')]
    public function testCacheKeyIsThePrimaryKey(string $database): void
    {
        $pdo = $this->freshDatabase($database);
        DatabaseHelper::applySchemaFile($pdo, DatabaseHelper::schemaFile($database));

        $this->assertSame(['cache_key'], $this->primaryKeyColumns($pdo, $database));
    }

    #[DataProvider('databases')]
    public function testExpiresAtIndexExists(string $database): void
    {
        $pdo = $this->freshDatabase($database);
        DatabaseHelper::applySchemaFile($pdo, DatabaseHelper::schemaFile($database));

        $this->assertSame(['expires_at'], $this->indexColumns($pdo, $database, 'idx_cache_expires_at'));
    }

    public function testPostgresTableIsUnlogged(): void
    {
        $pdo = $this->freshDatabase('pgsql');
        DatabaseHelper::applySchemaFile($pdo, DatabaseHelper::schemaFile('pgsql'));

        $persistence = $pdo->query("SELECT relpersistence FROM pg_class WHERE oid = to_regclass('cache')")
            ->fetchColumn();

        $this->assertSame('u', $persistence);
    }

    private function freshDatabase(string $database): PDO
    {
        $pdo = DatabaseHelper::connect($database);
        $pdo->exec('DROP TABLE IF EXISTS cache');

        return $pdo;
    }

    /**
     * @return list<string>
     */
    private function primaryKeyColumns(PDO $pdo, string $database): array
    {
        $sql = match ($database) {
            'pgsql' => "SELECT a.attname FROM pg_index i
                        JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
                        WHERE i.indrelid = to_regclass('cache') AND i.indisprimary",
            'mariadb' => "SELECT column_name FROM information_schema.statistics
                          WHERE table_schema = DATABASE() AND table_name = 'cache' AND index_name = 'PRIMARY'
                          ORDER BY seq_in_index",
            default => "SELECT name FROM pragma_table_info('cache') WHERE pk > 0 ORDER BY pk",
        };

        return array_map('strval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return list<string>
     */
    private function indexColumns(PDO $pdo, string $database, string $index): array
    {
        $stmt = match ($database) {
            'pgsql' => $pdo->prepare("SELECT a.attname FROM pg_index i
                        JOIN pg_class c ON c.oid = i.indexrelid
                        JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
                        WHERE i.indrelid = to_regclass('cache') AND c.relname = :index"),
            'mariadb' => $pdo->prepare("SELECT column_name FROM information_schema.statistics
                          WHERE table_schema = DATABASE() AND table_name = 'cache' AND index_name = :index
                          ORDER BY seq_in_index"),
            default => $pdo->prepare('SELECT name FROM pragma_index_info(:index) ORDER BY seqno'),
        };
        $stmt->execute(['index' => $index]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
