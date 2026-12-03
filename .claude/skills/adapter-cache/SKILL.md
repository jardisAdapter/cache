---
name: adapter-cache
description: PSR-16 multi-layer caching, write-through, namespace isolation. Use for CacheService, cache layers.
user-invocable: false
zone: post-active
persona: C
prerequisites: [foundation-architecture, foundation-patterns]
next: []
---

# CACHE_COMPONENT_SKILL
> jardisadapter/cache | NS: `JardisAdapter\Cache` | PSR-16 v3.0 multi-layer | PHP 8.2+

## ARCHITECTURE
```
Cache (Chain of Responsibility, implements CacheInterface)
  Immutable after construction — layers fixed via constructor
  Default internal CacheNull when no layers provided (no-op)
  L1: CacheMemory  (request-scoped)
  L2: CacheApcu / CacheRedis  (shared)
  L3: CacheDatabase  (durable)

get():            L1→L2→L3, stops on first hit, auto-populates faster layers (write-through)
set/delete/clear: applied to ALL layers
has():            true if found in ANY layer
```

## API / SIGNATURES
```php
// PSR-16 v3.0
get(string $key, mixed $default = null): mixed
set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
delete(string $key): bool
has(string $key): bool
clear(): bool
getMultiple(iterable $keys, mixed $default = null): iterable
setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
deleteMultiple(iterable $keys): bool

// Cache class
new Cache(array $caches = [])   // immutable after construction
$cache->getLayers(): array<int, CacheInterface>
```

## ADAPTERS
| Adapter | Constructor | Scope |
|---------|-------------|-------|
| `CacheNull` | `(?string $namespace = null)` | no-op |
| `CacheMemory` | `(?string $namespace = null)` | request |
| `CacheApcu` | `(?string $namespace = null)` | worker (shared FPM) |
| `CacheRedis` | `(Redis\|Closure $redis, ?string $namespace = null)` | distributed |
| `CacheDatabase` | `(PDO\|Closure $pdo, ?string $cacheTable, ?string $cacheKeyField, ?string $cacheValueField, ?string $cacheExpiresAt, ?string $namespace = null)` | durable |

`CacheRedis::getConnection(): Redis` / `CacheDatabase::getConnection(): PDO`

**Lazy provider:** the first parameter of `CacheRedis`/`CacheDatabase` also accepts `Closure(): Redis` / `Closure(): PDO`. Construction never calls it; the first cache access (including `getConnection()`) calls it once and memoizes the result on success. A provider exception propagates unchanged on that first access (not swallowed by graceful degradation). A ready `Redis`/`PDO` handle stays valid.

## SETUP
```php
use JardisAdapter\Cache\Cache;
use JardisAdapter\Cache\Adapter\{CacheMemory, CacheApcu, CacheRedis, CacheDatabase};

$requestCache   = new Cache([new CacheMemory('request'), new CacheApcu('request')]);
$sessionCache   = new Cache([new CacheRedis($redis, 'session')]);
$persistentCache = new Cache([new CacheRedis($redis, 'persistent'), new CacheDatabase($pdo, namespace: 'persistent')]);
$lazyCache      = new Cache([new CacheRedis(fn(): Redis => $connectRedis(), 'lazy'), new CacheDatabase(fn(): PDO => $connectPdo(), namespace: 'lazy')]);  // opened on first access

$cache = new Cache();   // internal NullCache, all ops no-op, returns true/default
```

## STORAGE BEHAVIOR
- Values are JSON-encoded for storage; if JSON encoding is not possible (e.g. certain objects), the adapter falls back to PHP `serialize()`/`unserialize()`.
- All adapters are immutable after construction (namespace fixed at construction time).
- All adapters share one internal base providing default `getMultiple`/`setMultiple`/`deleteMultiple` implementations.

## NAMESPACE
- Each adapter manages its own namespace via constructor.
- `Cache` has no namespace parameter.
- Keys: SHA-256 hashed, prefixed with namespace.
- `clear()` only affects keys with matching namespace prefix.

## DATABASE LAYER
- Drivers: PDO `pgsql`, `mysql` (MySQL/MariaDB), `sqlite`. Schema files: `resources/sql/{pgsql,mysql,sqlite}.sql` (table `cache`: `cache_key` PK, `cache_value`, `expires_at` Unix seconds or NULL, index on `expires_at`).
- Driver checked on the first `set()`, never on construction; unknown driver → `UnsupportedDatabaseDriverException` thrown from `set()` (earlier versions: `false`).
- Write: PostgreSQL `INSERT … ON CONFLICT (key) DO UPDATE`, MySQL/MariaDB and SQLite `REPLACE INTO`.
- PostgreSQL table is `UNLOGGED`: empty after a server crash, not replicated to standbys.
- MySQL/MariaDB: key = namespace + 64-char hash in `VARCHAR(255)` → namespace ≤ 191 characters.
- NUL limit on PostgreSQL: `TEXT` cannot hold a NUL byte; a `serialize()` fallback value may contain one (e.g. `"\0"` next to `INF`, binary data). `set()` returns false on PostgreSQL when the serialized value contains a NUL byte; a previous value stays. No `BYTEA` variant.
- `$cacheDb->cleanExpired()` deletes expired rows; `get()`/`has()` only remove the entry they hit. Nothing schedules `cleanExpired()` — it needs a caller (cron, scheduler, worker).

## OPEN TRANSACTION
- While `PDO::inTransaction()` is true, `set()`, `delete()`, `clear()`, `cleanExpired()` run inside a savepoint. Failure → `ROLLBACK TO SAVEPOINT`, returns `false`, the caller's transaction stays usable (PostgreSQL would abort it otherwise).
- Success joins the caller's transaction: outer `commit()` keeps the entry, outer `rollBack()` takes it with it.
- Reads (`get()`, `has()`) run inside a savepoint as well: a failing read returns `$default` / `false`, the caller's transaction stays usable. An expired hit is deleted after the read's savepoint is released (no nesting).
- No open transaction → no savepoint.
- A front layer (memory/apcu) is not transactional: outer `rollBack()` removes only the db row; the front layer keeps the entry until TTL/process end.

```php
$pdo->beginTransaction();
$cache = new CacheDatabase($pdo, namespace: 'orders');
$cache->set('order:42', ['status' => 'paid']);   // false on failure, $pdo transaction still usable
$pdo->rollBack();                                 // entry gone as well
```

## EXCEPTIONS
| Exception | Trigger |
|-----------|---------|
| `JardisAdapter\Cache\Exception\InvalidArgumentException` | Empty/whitespace key in `hash()` |
| `RedisException` | Caught → returns `$default` / `false` |
| `PDOException` | Caught → returns `$default` / `false` |
| `JardisAdapter\Cache\Exception\UnsupportedDatabaseDriverException` | `CacheDatabase::set()` on a PDO driver other than pgsql/mysql/sqlite — not caught |

Graceful degradation: failed ops return `false`.

## LAYER
- Domain: NEVER imports cache.
- Application: inject `CacheInterface`.
- Infrastructure: configure layers via constructor.
- Logging/metrics: Decorator on `CacheInterface` — never inside the package.
