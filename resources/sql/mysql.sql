-- Cache table for jardisadapter/cache (CacheDatabase) — MySQL / MariaDB
-- Create this table in your application database to use the database cache layer.
-- PostgreSQL variant: pgsql.sql, SQLite variant: sqlite.sql (same columns and index).
--
-- cache_key uses a binary collation: keys start with the namespace, and namespaces that
-- differ only in upper/lower case must stay apart (primary key and clear() prefix match).
-- cache_value is LONGTEXT because TEXT stops at 64 KB.
-- expires_at holds a Unix timestamp in seconds, NULL means no expiry.

CREATE TABLE IF NOT EXISTS cache (
    cache_key VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL PRIMARY KEY,
    cache_value LONGTEXT NOT NULL,
    expires_at BIGINT NULL DEFAULT NULL,
    INDEX idx_cache_expires_at (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
