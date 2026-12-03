-- Cache table for jardisadapter/cache (CacheDatabase) — PostgreSQL
-- Create this table in your application database to use the database cache layer.
-- MySQL / MariaDB variant: mysql.sql, SQLite variant: sqlite.sql (same columns and index).
--
-- UNLOGGED: a cache can be rebuilt, so the table skips the write-ahead log. Its rows are
-- emptied after a crash and are not replicated to standby servers.
-- expires_at holds a Unix timestamp in seconds, NULL means no expiry.

CREATE UNLOGGED TABLE IF NOT EXISTS cache (
    cache_key TEXT PRIMARY KEY,
    cache_value TEXT NOT NULL,
    expires_at BIGINT NULL DEFAULT NULL
);

CREATE INDEX IF NOT EXISTS idx_cache_expires_at ON cache (expires_at);
