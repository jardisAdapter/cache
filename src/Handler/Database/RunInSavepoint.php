<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Handler\Database;

use Closure;
use PDO;
use Throwable;

/**
 * Runs one cache command inside a savepoint when the caller holds an open transaction.
 *
 * Without an open transaction the command runs as it is, no savepoint is set. Inside one,
 * a failing command (it throws, or it reports false) is rolled back to the savepoint, so
 * the caller's transaction stays usable — on PostgreSQL a failed statement would otherwise
 * abort it. A successful command is released into the caller's transaction and follows
 * its commit() or rollBack(). SAVEPOINT, ROLLBACK TO SAVEPOINT and RELEASE SAVEPOINT are
 * the same on PostgreSQL, MySQL/MariaDB and SQLite.
 */
final class RunInSavepoint
{
    private const SAVEPOINT = 'jardis_cache_command';

    /**
     * @param Closure(): bool $command
     * @return bool false if the command failed (and was rolled back to the savepoint)
     * @throws Throwable whatever the command throws, after the rollback to the savepoint
     */
    public function __invoke(PDO $pdo, Closure $command): bool
    {
        if (!$pdo->inTransaction()) {
            return $command();
        }

        if ($pdo->exec('SAVEPOINT ' . self::SAVEPOINT) === false) {
            return false;
        }

        try {
            $succeeded = $command();
        } catch (Throwable $e) {
            $this->rollBackToSavepoint($pdo);
            throw $e;
        }

        if (!$succeeded) {
            $this->rollBackToSavepoint($pdo);
            return false;
        }

        return $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT) !== false;
    }

    private function rollBackToSavepoint(PDO $pdo): void
    {
        $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
        $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
    }
}
