<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Tests\Unit\Handler\Database;

use JardisAdapter\Cache\Handler\Database\RunInSavepoint;
use PDO;
use PDOException;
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

    public function testSavepointThatCannotBeReleasedReportsFalseInsteadOfTheResult(): void
    {
        $pdo = new class ('sqlite::memory:') extends PDO {
            public function exec(string $statement): int|false
            {
                return str_starts_with($statement, 'RELEASE') ? false : parent::exec($statement);
            }
        };
        $pdo->beginTransaction();

        $this->assertFalse((new RunInSavepoint())($pdo, static fn (): array => ['id' => 7]));
    }

    public function testWithoutTransactionTheResultOfTheCommandIsReturned(): void
    {
        $pdo = $this->pdo();
        $this->insert($pdo, 7);

        $row = (new RunInSavepoint())($pdo, function () use ($pdo): mixed {
            $this->assertFalse($pdo->inTransaction(), 'no savepoint may open a transaction');
            return $this->fetchRow($pdo, 7);
        });

        $this->assertSame(['id' => 7], $row);
    }

    public function testResultOfASuccessfulCommandIsReturnedAndTheSavepointReleased(): void
    {
        $pdo = $this->pdo();
        $this->insert($pdo, 7);
        $pdo->beginTransaction();

        $row = (new RunInSavepoint())($pdo, fn (): mixed => $this->fetchRow($pdo, 7));

        $this->assertSame(['id' => 7], $row);
        $this->assertTrue($pdo->inTransaction());
        try {
            $pdo->exec('RELEASE SAVEPOINT jardis_cache_command');
            $this->fail('The savepoint must already be released');
        } catch (PDOException $e) {
            $this->assertStringContainsString('no such savepoint', $e->getMessage());
        }
    }

    public function testReadWithoutRowReturnsFalseAndOuterTransactionCommits(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $this->insert($pdo, 1);

        $row = (new RunInSavepoint())($pdo, fn (): mixed => $this->fetchRow($pdo, 99));

        $this->assertFalse($row);
        $pdo->commit();
        $this->assertSame([1], $this->ids($pdo));
    }

    public function testFailingReadIsRolledBackToTheSavepointAndTheExceptionPropagates(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $this->insert($pdo, 1);

        try {
            (new RunInSavepoint())($pdo, function () use ($pdo): mixed {
                $this->insert($pdo, 2);
                return $pdo->query('SELECT id FROM table_that_does_not_exist')->fetch(PDO::FETCH_ASSOC);
            });
            $this->fail('The exception of the read must propagate');
        } catch (PDOException) {
        }

        $this->assertTrue($pdo->inTransaction());
        $this->insert($pdo, 3);
        $pdo->commit();
        $this->assertSame([1, 3], $this->ids($pdo));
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

    private function fetchRow(PDO $pdo, int $id): mixed
    {
        $stmt = $pdo->prepare('SELECT id FROM probe WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @return list<int>
     */
    private function ids(PDO $pdo): array
    {
        return array_map('intval', $pdo->query('SELECT id FROM probe ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }
}
