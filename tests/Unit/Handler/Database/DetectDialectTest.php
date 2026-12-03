<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Tests\Unit\Handler\Database;

use JardisAdapter\Cache\Adapter\CacheDatabase;
use JardisAdapter\Cache\Data\DatabaseDialect;
use JardisAdapter\Cache\Exception\UnsupportedDatabaseDriverException;
use JardisAdapter\Cache\Handler\Database\DetectDialect;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DetectDialectTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: DatabaseDialect}>
     */
    public static function supportedDrivers(): array
    {
        return [
            'pgsql' => ['pgsql', DatabaseDialect::Pgsql],
            'mysql (MySQL/MariaDB)' => ['mysql', DatabaseDialect::Mysql],
            'sqlite' => ['sqlite', DatabaseDialect::Sqlite],
        ];
    }

    #[DataProvider('supportedDrivers')]
    public function testSupportedDriverMapsToDialect(string $driver, DatabaseDialect $expected): void
    {
        $this->assertSame($expected, (new DetectDialect())($this->pdoReporting($driver)));
    }

    public function testRealSqlitePdoIsSqliteDialect(): void
    {
        $this->assertSame(DatabaseDialect::Sqlite, (new DetectDialect())(new PDO('sqlite::memory:')));
    }

    public function testUnknownDriverThrowsNamingTheDriver(): void
    {
        $this->expectException(UnsupportedDatabaseDriverException::class);
        $this->expectExceptionMessageMatches("/Unsupported PDO driver 'oci'/");

        (new DetectDialect())($this->pdoReporting('oci'));
    }

    public function testUnknownDriverThrowsFromSetInsteadOfReportingFalse(): void
    {
        $cache = new CacheDatabase($this->pdoReporting('oci'));

        $this->expectException(UnsupportedDatabaseDriverException::class);
        $this->expectExceptionMessageMatches("/Unsupported PDO driver 'oci'/");

        $cache->set('key', 'value');
    }

    public function testConstructorDoesNotAskForTheDriver(): void
    {
        $pdo = $this->pdoReporting('oci');

        new CacheDatabase($pdo);

        $this->assertSame(0, $pdo->driverQueries);
    }

    public function testDriverIsAskedOnceAcrossSeveralSets(): void
    {
        $pdo = $this->pdoReporting('sqlite');
        $pdo->exec('CREATE TABLE cache (cache_key TEXT PRIMARY KEY, cache_value TEXT NOT NULL, expires_at INTEGER)');
        $cache = new CacheDatabase($pdo);

        $this->assertTrue($cache->set('first', 1));
        $this->assertTrue($cache->set('second', 2));

        $this->assertSame(1, $pdo->driverQueries);
    }

    /**
     * SQLite in-memory PDO that reports the given driver name and counts the queries for it.
     */
    private function pdoReporting(string $driver): PDO
    {
        return new class ($driver) extends PDO {
            public int $driverQueries = 0;

            public function __construct(private readonly string $driver)
            {
                parent::__construct('sqlite::memory:');
                $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            }

            public function getAttribute(int $attribute): mixed
            {
                if ($attribute === PDO::ATTR_DRIVER_NAME) {
                    $this->driverQueries++;

                    return $this->driver;
                }

                return parent::getAttribute($attribute);
            }
        };
    }
}
