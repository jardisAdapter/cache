<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Adapter;

use Closure;
use JardisAdapter\Cache\Data\DialectCapabilities;
use JardisAdapter\Cache\Exception\UnsupportedDatabaseDriverException;
use JardisAdapter\Cache\Handler\Database\DetectDialect;
use JardisAdapter\Cache\Handler\Database\RunInSavepoint;
use JardisAdapter\Cache\Handler\Database\SelectDialectStrategy;
use PDO;
use PDOException;

/**
 * Database-based cache implementation using PDO (PostgreSQL, MySQL/MariaDB, SQLite).
 *
 * Takes either a ready PDO handle or a provider `Closure(): PDO`. A provider is
 * invoked lazily on the first cache access (including getConnection()) and its
 * result is reused afterwards; construction never calls it. An exception thrown by
 * the provider is not swallowed by the graceful degradation of the cache methods,
 * it reaches the caller unchanged (and the provider is called again on the next access).
 *
 * The SQL dialect is determined on the first set(), never on construction; an unsupported
 * PDO driver throws UnsupportedDatabaseDriverException from set(). When the caller holds an
 * open transaction on the PDO, every query — set(), delete(), clear(), cleanExpired() and the
 * reads of get() and has() — runs inside a savepoint: a failing write reports false, a failing
 * read returns the default (get()) or false (has()), and the caller's transaction stays usable.
 * On PostgreSQL, set() refuses a value whose serialized form contains a NUL byte (false).
 */
class CacheDatabase extends AbstractCache
{
    /** @var PDO|Closure(): PDO */
    private PDO|Closure $connection;
    private string $cacheTable;
    private string $cacheKeyField;
    private string $cacheValueField;
    private string $cacheExpiresAt;
    private ?DialectCapabilities $capabilities = null;
    private DetectDialect $detectDialect;
    private SelectDialectStrategy $selectDialectStrategy;
    private RunInSavepoint $runInSavepoint;

    /**
     * @param PDO|Closure(): PDO $pdo connected handle or lazy provider
     */
    public function __construct(
        PDO|Closure $pdo,
        ?string $cacheTable = 'cache',
        ?string $cacheKeyField = 'cache_key',
        ?string $cacheValueField = 'cache_value',
        ?string $cacheExpiresAt = 'expires_at',
        ?string $namespace = null
    ) {
        parent::__construct($namespace);
        $this->connection = $pdo;
        $this->cacheTable = $cacheTable ?? 'cache';
        $this->cacheKeyField = $cacheKeyField ?? 'cache_key';
        $this->cacheValueField = $cacheValueField ?? 'cache_value';
        $this->cacheExpiresAt = $cacheExpiresAt ?? 'expires_at';
        $this->detectDialect = new DetectDialect();
        $this->selectDialectStrategy = new SelectDialectStrategy(
            $this->cacheTable,
            $this->cacheKeyField,
            $this->cacheValueField,
            $this->cacheExpiresAt
        );
        $this->runInSavepoint = new RunInSavepoint();
    }

    /**
     * Get the underlying PDO connection.
     *
     * Use cases:
     * - Connection sharing between Domain instances (SharedResource)
     * - Health monitoring and connection status checks
     */
    public function getConnection(): PDO
    {
        $connection = $this->connection;
        if ($connection instanceof Closure) {
            $connection = $connection();
            $this->connection = $connection;
        }

        return $connection;
    }

    /**
     * @param string $key
     * @param mixed $default
     * @return mixed
     * @throws \JardisAdapter\Cache\Exception\InvalidArgumentException
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $pdo = $this->getConnection();
        try {
            $hashedKey = $this->hash($key);

            $sql = "SELECT {$this->cacheValueField}, {$this->cacheExpiresAt}
                    FROM {$this->cacheTable}
                    WHERE {$this->cacheKeyField} = :key";

            $result = ($this->runInSavepoint)($pdo, $this->fetchRow($pdo, $sql, $hashedKey));

            if (!$result) {
                return $default;
            }

            $expiresAt = $result[$this->cacheExpiresAt];
            if ($expiresAt !== null && $expiresAt <= time()) {
                $this->delete($key);
                return $default;
            }

            return $this->decode($result[$this->cacheValueField]);
        } catch (PDOException $e) {
            return $default;
        }
    }

    /**
     * set() returns false on PostgreSQL when the serialized value contains a NUL byte;
     * a previous value stays.
     *
     * @param string $key
     * @param mixed $value
     * @param int|\DateInterval|null $ttl
     * @return bool
     * @throws \JardisAdapter\Cache\Exception\InvalidArgumentException
     * @throws UnsupportedDatabaseDriverException if the PDO driver is none of pgsql, mysql, sqlite
     */
    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $pdo = $this->getConnection();
        $capabilities = $this->capabilities($pdo);
        try {
            $expiresAt = $this->ttl($ttl);

            if ($expiresAt === 0) {
                $this->delete($key);
                return true;
            }

            $hashedKey = $this->hash($key);
            $encodedValue = $this->encode($value);
            if (!($capabilities->accepts)($encodedValue)) {
                return false;
            }
            $sql = $capabilities->upsertSql;

            return ($this->runInSavepoint)(
                $pdo,
                static function () use ($pdo, $sql, $hashedKey, $encodedValue, $expiresAt): bool {
                    $stmt = $pdo->prepare($sql);
                    $stmt->bindValue(':key', $hashedKey, PDO::PARAM_STR);
                    $stmt->bindValue(':value', $encodedValue, PDO::PARAM_STR);
                    $stmt->bindValue(
                        ':expires_at',
                        $expiresAt,
                        $expiresAt === null ? PDO::PARAM_NULL : PDO::PARAM_INT
                    );

                    return $stmt->execute();
                }
            );
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * @param string $key
     * @return bool
     * @throws \JardisAdapter\Cache\Exception\InvalidArgumentException
     */
    public function delete(string $key): bool
    {
        $pdo = $this->getConnection();
        try {
            $hashedKey = $this->hash($key);

            $sql = "DELETE FROM {$this->cacheTable} WHERE {$this->cacheKeyField} = :key";

            return ($this->runInSavepoint)($pdo, static function () use ($pdo, $sql, $hashedKey): bool {
                $stmt = $pdo->prepare($sql);
                $stmt->bindValue(':key', $hashedKey, PDO::PARAM_STR);

                return $stmt->execute();
            });
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * @return bool
     */
    public function clear(): bool
    {
        $pdo = $this->getConnection();
        try {
            $namespace = $this->namespace();
            $table = $this->cacheTable;
            $keyField = $this->cacheKeyField;

            return ($this->runInSavepoint)($pdo, static function () use ($pdo, $namespace, $table, $keyField): bool {
                if (empty($namespace)) {
                    return $pdo->prepare("DELETE FROM {$table}")->execute();
                }

                $stmt = $pdo->prepare("DELETE FROM {$table} WHERE {$keyField} LIKE :namespace");
                $stmt->bindValue(':namespace', $namespace . '%', PDO::PARAM_STR);

                return $stmt->execute();
            });
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * @param string $key
     * @return bool
     * @throws \JardisAdapter\Cache\Exception\InvalidArgumentException
     */
    public function has(string $key): bool
    {
        $pdo = $this->getConnection();
        try {
            $hashedKey = $this->hash($key);

            $sql = "SELECT {$this->cacheExpiresAt}
                    FROM {$this->cacheTable}
                    WHERE {$this->cacheKeyField} = :key";

            $result = ($this->runInSavepoint)($pdo, $this->fetchRow($pdo, $sql, $hashedKey));

            if (!$result) {
                return false;
            }

            $expiresAt = $result[$this->cacheExpiresAt];
            if ($expiresAt !== null && $expiresAt <= time()) {
                $this->delete($key);
                return false;
            }

            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    public function cleanExpired(): bool
    {
        $pdo = $this->getConnection();
        try {
            $currentTime = time();

            $sql = "DELETE FROM {$this->cacheTable}
                    WHERE {$this->cacheExpiresAt} IS NOT NULL
                    AND {$this->cacheExpiresAt} <= :current_time";

            return ($this->runInSavepoint)($pdo, static function () use ($pdo, $sql, $currentTime): bool {
                $stmt = $pdo->prepare($sql);
                $stmt->bindValue(':current_time', $currentTime, PDO::PARAM_INT);

                return $stmt->execute();
            });
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * The read of one row by its hashed key, as a command for RunInSavepoint. The caller
     * evaluates the row (expiry, delete()) only after the savepoint has been released.
     *
     * @return Closure(): (array<string, mixed>|false) the row by column name, false when there is none
     */
    private function fetchRow(PDO $pdo, string $sql, string $hashedKey): Closure
    {
        return static function () use ($pdo, $sql, $hashedKey): array|false {
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(':key', $hashedKey, PDO::PARAM_STR);
            $stmt->execute();

            return $stmt->fetch(PDO::FETCH_ASSOC);
        };
    }

    /**
     * The dialect-specific building blocks of the connection, determined once on first use.
     *
     * @throws UnsupportedDatabaseDriverException
     */
    private function capabilities(PDO $pdo): DialectCapabilities
    {
        return $this->capabilities ??= ($this->selectDialectStrategy)(($this->detectDialect)($pdo));
    }
}
