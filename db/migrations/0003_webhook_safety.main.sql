-- Webhook safety (lib/Webhooks.php). Never edit: fix forward with a new migration.
-- The tables exist from the baseline; runSql adds the columns they lack.

CREATE TABLE IF NOT EXISTS webhook_endpoints (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    url VARCHAR(500) NOT NULL DEFAULT '',
    secret VARCHAR(120) NOT NULL DEFAULT '',
    events VARCHAR(500) NOT NULL DEFAULT '*',
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    secret_prev VARCHAR(120) NOT NULL DEFAULT '',
    secret_prev_until VARCHAR(32) NOT NULL DEFAULT '',
    consecutive_failures INTEGER NOT NULL DEFAULT 0,
    paused_at VARCHAR(32) NOT NULL DEFAULT '',
    paused_reason VARCHAR(300) NOT NULL DEFAULT '',
    last_success_at VARCHAR(32) NOT NULL DEFAULT '',
    last_failure_at VARCHAR(32) NOT NULL DEFAULT '',
    created_by VARCHAR(160) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS webhook_deliveries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    endpoint_id INTEGER NOT NULL,
    event VARCHAR(80) NOT NULL DEFAULT '',
    payload TEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    last_code INTEGER NOT NULL DEFAULT 0,
    last_error VARCHAR(300) NOT NULL DEFAULT '',
    next_attempt_at VARCHAR(32) NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    duration_ms INTEGER NOT NULL DEFAULT 0,
    is_test INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS idx_wh_deliv_endpoint ON webhook_deliveries (endpoint_id, id);
