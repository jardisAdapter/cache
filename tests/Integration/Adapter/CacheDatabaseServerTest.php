<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Tests\Integration\Adapter;

use JardisAdapter\Cache\Adapter\CacheDatabase;
use JardisAdapter\Cache\Tests\Integration\DatabaseHelper;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CacheDatabase against database servers (PostgreSQL 18, MariaDB 11.8 from
 * support/docker-compose.yml), on the table of the shipped schema files.
 *
 * Every case stores through set() first and asserts that set() succeeded, so a failing
 * write is reported as such and not as a missing value later on. Expiry is simulated by
 * moving expires_at into the past (no sleep).
 */
class CacheDatabaseServerTest extends TestCase
{
    private const CUSTOM_TABLE = 'app_cache_entries';

    private ?PDO $pdo = null;

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

        $this->pdo->exec('DELETE FROM cache');
        $this->pdo->exec('DROP TABLE IF EXISTS ' . self::CUSTOM_TABLE);
        $this->pdo = null;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function servers(): array
    {
        return ['pgsql' => ['pgsql'], 'mariadb' => ['mariadb']];
    }

    #[DataProvider('servers')]
    public function testSetThenGetReturnsStoredValue(string $database): void
    {
        $cache = new CacheDatabase($this->open($database));

        $this->assertTrue($cache->set('key', ['a' => 1, 'b' => 'two']), 'set() must store the entry');
        $this->assertSame(['a' => 1, 'b' => 'two'], $cache->get('key'));
    }

    #[DataProvider('servers')]
    public function testHasReportsOnlyStoredKeys(string $database): void
    {
        $cache = new CacheDatabase($this->open($database));

        $this->assertTrue($cache->set('key', 'value'), 'set() must store the entry');
        $this->assertTrue($cache->has('key'));
        $this->assertFalse($cache->has('other'));
    }

    #[DataProvider('servers')]
    public function testDeleteRemovesEntry(string $database): void
    {
        $cache = new CacheDatabase($this->open($database));

        $this->assertTrue($cache->set('key', 'value'), 'set() must store the entry');
        $this->assertTrue($cache->delete('key'));
        $this->assertFalse($cache->has('key'));
        $this->assertSame('default', $cache->get('key', 'default'));
    }

    #[DataProvider('servers')]
    public function testClearRemovesAllEntries(string $database): void
    {
        $cache = new CacheDatabase($this->open($database));

        $this->assertTrue($cache->set('first', 1), 'set() must store the entry');
        $this->assertTrue($cache->set('second', 2), 'set() must store the entry');
        $this->assertTrue($cache->clear());
        $this->assertFalse($cache->has('first'));
        $this->assertFalse($cache->has('second'));
    }

    #[DataProvider('servers')]
    public function testSetOverwritesExistingEntry(string $database): void
    {
        $cache = new CacheDatabase($this->open($database));

        $this->assertTrue($cache->set('key', 'old'), 'set() must store the entry');
        $this->assertTrue($cache->set('key', 'new'), 'set() must overwrite the entry');
        $this->assertSame('new', $cache->get('key'));
    }

    #[DataProvider('servers')]
    public function testExpiredEntryIsNeitherReturnedNorReported(string $database): void
    {
        $pdo = $this->open($database);
        $cache = new CacheDatabase($pdo);

        $this->assertTrue($cache->set('key', 'value', 3600), 'set() must store the entry');
        $this->assertSame('value', $cache->get('key'));

        $this->ageAllEntriesWithExpiry($pdo);

        $this->assertFalse($cache->has('key'));
        $this->assertSame('default', $cache->get('key', 'default'));
    }

    #[DataProvider('servers')]
    public function testCleanExpiredRemovesOnlyExpiredEntries(string $database): void
    {
        $pdo = $this->open($database);
        $cache = new CacheDatabase($pdo);

        $this->assertTrue($cache->set('expiring', 'gone', 3600), 'set() must store the entry');
        $this->assertTrue($cache->set('forever', 'stays'), 'set() must store the entry');
        $this->ageAllEntriesWithExpiry($pdo);

        $this->assertTrue($cache->cleanExpired());

        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM cache')->fetchColumn());
        $this->assertSame('stays', $cache->get('forever'));
    }

    #[DataProvider('servers')]
    public function testNamespacesDifferingOnlyInCaseStayApart(string $database): void
    {
        $pdo = $this->open($database);
        $lower = new CacheDatabase($pdo, namespace: 'tenant');
        $upper = new CacheDatabase($pdo, namespace: 'Tenant');

        $this->assertTrue($lower->set('key', 'lower'), 'set() must store the entry');
        $this->assertTrue($upper->set('key', 'upper'), 'set() must store the entry');
        $this->assertSame('lower', $lower->get('key'));
        $this->assertSame('upper', $upper->get('key'));

        $this->assertTrue($upper->clear());

        $this->assertSame('lower', $lower->get('key'));
        $this->assertNull($upper->get('key'));
    }

    #[DataProvider('servers')]
    public function testValueLargerThan64KbRoundTrips(string $database): void
    {
        $cache = new CacheDatabase($this->open($database));
        $value = str_repeat('0123456789abcdef', 4500);

        $this->assertGreaterThan(65535, strlen($value));
        $this->assertTrue($cache->set('large', $value), 'set() must store the entry');
        $this->assertSame($value, $cache->get('large'));
    }

    /**
     * A value json_encode() rejects (INF) falls back to serialize(); here the serialized
     * form carries a NUL byte. No BYTEA column is built for it (D17).
     *
     * Leiter NUL-Fall pg 2026-12-03: pdo_pgsql cuts a TEXT value at the NUL byte without an
     * error, so on PostgreSQL set() refuses the value (false), writes nothing and keeps a
     * previous value. MariaDB stores it unshortened — the PSR-16 round trip.
     */
    #[DataProvider('servers')]
    public function testNonJsonValueWithNulByteRoundTrips(string $database): void
    {
        $pdo = $this->open($database);
        $cache = new CacheDatabase($pdo);
        $value = ['text' => "a\0b", 'number' => INF];

        if ($database === 'pgsql') {
            $this->assertFalse($cache->set('binary', $value), 'set() must refuse a value PostgreSQL would cut');
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM cache')->fetchColumn());
            $this->assertFalse($cache->has('binary'));
            $this->assertSame('default', $cache->get('binary', 'default'));

            $this->assertTrue($cache->set('binary', 'previous'), 'set() must store the entry');
            $this->assertFalse($cache->set('binary', $value), 'set() must refuse a value PostgreSQL would cut');
            $this->assertSame('previous', $cache->get('binary'), 'a refused set() must keep the previous value');

            return;
        }

        $this->assertTrue($cache->set('binary', $value), 'set() must store the entry');

        $stored = $pdo->query('SELECT cache_value FROM cache')->fetchColumn();
        $this->assertIsString($stored);
        $this->assertStringContainsString("\0", $stored, 'the serialized value must reach the table unshortened');
        $this->assertSame($value, $cache->get('binary'));
    }

    public function testPostgresWithCustomTableAndColumnNames(): void
    {
        $pdo = $this->open('pgsql');
        $pdo->exec('DROP TABLE IF EXISTS ' . self::CUSTOM_TABLE);
        $pdo->exec('CREATE TABLE ' . self::CUSTOM_TABLE . ' (
            entry_key TEXT PRIMARY KEY,
            entry_value TEXT NOT NULL,
            entry_expires BIGINT NULL
        )');
        $cache = new CacheDatabase($pdo, self::CUSTOM_TABLE, 'entry_key', 'entry_value', 'entry_expires');

        $this->assertTrue($cache->set('key', 'value', 3600), 'set() must store the entry');
        $this->assertTrue($cache->set('key', 'replaced', 3600), 'set() must overwrite the entry');
        $this->assertSame('replaced', $cache->get('key'));
        $this->assertTrue($cache->has('key'));
        $this->assertTrue($cache->delete('key'));
        $this->assertFalse($cache->has('key'));
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM cache')->fetchColumn());
    }

    private function open(string $database): PDO
    {
        $this->pdo = DatabaseHelper::createCacheDatabase($database);

        return $this->pdo;
    }

    private function ageAllEntriesWithExpiry(PDO $pdo): void
    {
        $stmt = $pdo->prepare('UPDATE cache SET expires_at = :past WHERE expires_at IS NOT NULL');
        $stmt->bindValue(':past', time() - 60, PDO::PARAM_INT);
        $stmt->execute();
    }
}
