<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Tests\Integration\Adapter;

use JardisAdapter\Cache\Adapter\CacheDatabase;
use JardisAdapter\Cache\Tests\Integration\DatabaseHelper;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CacheDatabase on a PDO whose caller holds an open transaction (plain PDO, no
 * transaction helper).
 *
 * Failure cases: a second CacheDatabase on the same PDO points at a table that does not
 * exist, so each command fails on every database regardless of its SQL dialect. A
 * write/delete command reports false, get() returns the default and has() returns false;
 * the caller's transaction must stay usable — a second row is inserted and both rows are
 * committed.
 *
 * Success cases: an entry written inside the caller's transaction follows that
 * transaction — gone after rollBack(), present after commit().
 */
class CacheDatabaseOpenTransactionTest extends TestCase
{
    private const PROBE_TABLE = 'cache_tx_probe';
    private const MISSING_TABLE = 'cache_table_that_does_not_exist';

    private ?PDO $pdo = null;

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->pdo->exec('DROP TABLE IF EXISTS ' . self::PROBE_TABLE);
        $this->pdo->exec('DELETE FROM cache');
        $this->pdo = null;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function databases(): array
    {
        return ['pgsql' => ['pgsql'], 'mariadb' => ['mariadb'], 'sqlite' => ['sqlite']];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function failingCommands(): array
    {
        $cases = [];
        foreach (array_keys(self::databases()) as $database) {
            foreach (['set', 'delete', 'clear', 'cleanExpired'] as $command) {
                $cases[$database . ' ' . $command] = [$database, $command];
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function reads(): array
    {
        $cases = [];
        foreach (array_keys(self::databases()) as $database) {
            foreach (['get', 'has'] as $read) {
                $cases[$database . ' ' . $read] = [$database, $read];
            }
        }

        return $cases;
    }

    #[DataProvider('failingCommands')]
    public function testFailingCacheCommandLeavesOuterTransactionUsable(string $database, string $command): void
    {
        $pdo = $this->open($database);
        $broken = new CacheDatabase($pdo, self::MISSING_TABLE);

        $pdo->beginTransaction();
        $this->insertProbe($pdo, 1);

        $result = match ($command) {
            'set' => $broken->set('key', 'value'),
            'delete' => $broken->delete('key'),
            'clear' => $broken->clear(),
            'cleanExpired' => $broken->cleanExpired(),
        };
        $this->assertFalse($result, "{$command}() on a missing table must report false");

        $this->insertProbe($pdo, 2);
        $pdo->commit();

        $this->assertSame([1, 2], $this->probeIds($pdo));
    }

    #[DataProvider('reads')]
    public function testFailingReadLeavesOuterTransactionUsable(string $database, string $read): void
    {
        $pdo = $this->open($database);
        $broken = new CacheDatabase($pdo, self::MISSING_TABLE);

        $pdo->beginTransaction();
        $this->insertProbe($pdo, 1);

        match ($read) {
            'get' => $this->assertSame('fallback', $broken->get('key', 'fallback'), 'get() must return the default'),
            'has' => $this->assertFalse($broken->has('key'), 'has() on a missing table must report false'),
        };

        $this->insertProbe($pdo, 2);
        $pdo->commit();

        $this->assertSame([1, 2], $this->probeIds($pdo));
    }

    /**
     * The expired entry is removed by delete() after the read has finished; the read and the
     * delete both join the caller's transaction and the transaction commits.
     */
    #[DataProvider('reads')]
    public function testExpiredEntryReadInTransactionIsRemovedAndOuterTransactionCommits(
        string $database,
        string $read
    ): void {
        $pdo = $this->open($database);
        $cache = new CacheDatabase($pdo);
        $this->assertTrue($cache->set('key', 'value'), 'set() must store the entry');
        $pdo->exec('UPDATE cache SET expires_at = 1');

        $pdo->beginTransaction();
        match ($read) {
            'get' => $this->assertSame('fallback', $cache->get('key', 'fallback'), 'expired entry: default'),
            'has' => $this->assertFalse($cache->has('key'), 'expired entry: false'),
        };
        $this->insertProbe($pdo, 1);
        $pdo->commit();

        $this->assertSame([1], $this->probeIds($pdo));
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM cache')->fetchColumn());
    }

    #[DataProvider('databases')]
    public function testEntryWrittenInTransactionIsGoneAfterRollback(string $database): void
    {
        $pdo = $this->open($database);
        $cache = new CacheDatabase($pdo);

        $pdo->beginTransaction();
        $this->assertTrue($cache->set('key', 'value'), 'set() must store the entry');
        $this->assertTrue($cache->has('key'));
        $pdo->rollBack();

        $this->assertFalse($cache->has('key'));
    }

    #[DataProvider('databases')]
    public function testEntryWrittenInTransactionIsKeptAfterCommit(string $database): void
    {
        $pdo = $this->open($database);
        $cache = new CacheDatabase($pdo);

        $pdo->beginTransaction();
        $this->assertTrue($cache->set('key', 'value'), 'set() must store the entry');
        $pdo->commit();

        $this->assertSame('value', $cache->get('key'));
    }

    /**
     * Cache table from the shipped schema file, probe table freshly created, the missing
     * table really missing. All DDL runs here, before any transaction is opened.
     */
    private function open(string $database): PDO
    {
        $pdo = DatabaseHelper::createCacheDatabase($database);
        $pdo->exec('DROP TABLE IF EXISTS ' . self::MISSING_TABLE);
        $pdo->exec('DROP TABLE IF EXISTS ' . self::PROBE_TABLE);
        $pdo->exec('CREATE TABLE ' . self::PROBE_TABLE . ' (id INT PRIMARY KEY, note VARCHAR(20) NOT NULL)');
        $this->pdo = $pdo;

        return $pdo;
    }

    private function insertProbe(PDO $pdo, int $id): void
    {
        $stmt = $pdo->prepare('INSERT INTO ' . self::PROBE_TABLE . ' (id, note) VALUES (:id, :note)');
        $stmt->execute(['id' => $id, 'note' => 'row ' . $id]);
    }

    /**
     * @return list<int>
     */
    private function probeIds(PDO $pdo): array
    {
        $ids = $pdo->query('SELECT id FROM ' . self::PROBE_TABLE . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

        return array_map('intval', $ids);
    }
}
