<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Tests\Unit\Handler\Database;

use JardisAdapter\Cache\Handler\Database\RunInSavepoint;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * RunInSavepoint on SQLite in-memory. The server cases (PostgreSQL, MariaDB) are covered by
 * CacheDatabaseOpenTransactionTest; here the paths a PDO in ERRMODE_EXCEPTION never takes.
 */
class RunInSavepointTest extends TestCase
{
    public function testWithoutTransactionTheCommandRunsAsItIs(): void
    {
        $pdo = $this->pdo();

        $result = (new RunInSavepoint())($pdo, function () use ($pdo): bool {
            $this->assertFalse($pdo->inTransaction(), 'no savepoint may open a transaction');
            return $this->insert($pdo, 1);
        });

        $this->assertTrue($result);
        $this->assertSame([1], $this->ids($pdo));
    }

    public function testCommandReportingFalseIsRolledBackAndOuterTransactionCommits(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $this->insert($pdo, 1);

        $result = (new RunInSavepoint())($pdo, function () use ($pdo): bool {
            $this->insert($pdo, 2);
            return false;
        });

        $this->assertFalse($result);
        $this->insert($pdo, 3);
        $pdo->commit();
        $this->assertSame([1, 3], $this->ids($pdo));
    }

    public function testThrowingCommandIsRolledBackAndTheExceptionPropagates(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $error = new RuntimeException('command failed');

        try {
            (new RunInSavepoint())($pdo, function () use ($pdo, $error): bool {
                $this->insert($pdo, 2);
                throw $error;
            });
            $this->fail('The exception of the command must propagate');
        } catch (RuntimeException $e) {
            $this->assertSame($error, $e);
        }

        $this->assertTrue($pdo->inTransaction());
        $pdo->commit();
        $this->assertSame([], $this->ids($pdo));
    }

    public function testSuccessfulCommandFollowsTheOuterRollback(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();

        $this->assertTrue((new RunInSavepoint())($pdo, fn (): bool => $this->insert($pdo, 1)));

        $pdo->rollBack();
        $this->assertSame([], $this->ids($pdo));
    }

    public function testSavepointThatCannotBeSetSkipsTheCommand(): void
    {
        $pdo = new class ('sqlite::memory:') extends PDO {
            public function exec(string $statement): int|false
            {
                return str_starts_with($statement, 'SAVEPOINT') ? false : parent::exec($statement);
            }
        };
        $pdo->beginTransaction();
        $ran = false;

        $result = (new RunInSavepoint())($pdo, function () use (&$ran): bool {
            $ran = true;
            return true;
        });

        $this->assertFalse($result);
        $this->assertFalse($ran);
    }

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE probe (id INTEGER PRIMARY KEY)');

        return $pdo;
    }

    private function insert(PDO $pdo, int $id): bool
    {
        return $pdo->prepare('INSERT INTO probe (id) VALUES (:id)')->execute(['id' => $id]);
    }

    /**
     * @return list<int>
     */
    private function ids(PDO $pdo): array
    {
        return array_map('intval', $pdo->query('SELECT id FROM probe ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }
}
