<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Handler\Database;

use Closure;
use PDO;
use Throwable;

/**
 * Runs one cache command — a write or a read — inside a savepoint when the caller holds an
 * open transaction.
 *
 * Without an open transaction the command runs as it is, no savepoint is set. Inside one,
 * a failing command (it throws, or it returns false) is rolled back to the savepoint, so
 * the caller's transaction stays usable — on PostgreSQL a failed statement would otherwise
 * abort it. A successful command is released into the caller's transaction and follows
 * its commit() or rollBack(); its result is returned as it is. For a read, false is the
 * "no row" result of PDOStatement::fetch(): rolling back an unchanged savepoint is harmless.
 * SAVEPOINT, ROLLBACK TO SAVEPOINT and RELEASE SAVEPOINT are the same on PostgreSQL,
 * MySQL/MariaDB and SQLite.
 */
final class RunInSavepoint
{
    private const SAVEPOINT = 'jardis_cache_command';

    /**
     * @template T
     * @param Closure(): T $command
     * @return T|false the result of the command; false if the command returned false (rolled
     *                 back to the savepoint) or the savepoint could not be set or released
     * @throws Throwable whatever the command throws, after the rollback to the savepoint
     */
    public function __invoke(PDO $pdo, Closure $command): mixed
    {
        if (!$pdo->inTransaction()) {
            return $command();
        }

        if ($pdo->exec('SAVEPOINT ' . self::SAVEPOINT) === false) {
            return false;
        }

        try {
            $result = $command();
        } catch (Throwable $e) {
            $this->rollBackToSavepoint($pdo);
            throw $e;
        }

        if ($result === false) {
            $this->rollBackToSavepoint($pdo);
            return false;
        }

        if ($pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT) === false) {
            return false;
        }

        return $result;
    }

    private function rollBackToSavepoint(PDO $pdo): void
    {
        $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
        $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
    }
}
