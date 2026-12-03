-- Cache table for jardisadapter/cache (CacheDatabase) — SQLite
-- Create this table in your application database to use the database cache layer.
-- PostgreSQL variant: pgsql.sql, MySQL / MariaDB variant: mysql.sql (same columns and index).
--
-- expires_at holds a Unix timestamp in seconds, NULL means no expiry.

CREATE TABLE IF NOT EXISTS cache (
    cache_key TEXT PRIMARY KEY,
    cache_value TEXT NOT NULL,
    expires_at INTEGER
);

CREATE INDEX IF NOT EXISTS idx_cache_expires_at ON cache (expires_at);
