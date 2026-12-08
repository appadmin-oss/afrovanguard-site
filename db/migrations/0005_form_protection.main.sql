-- Form protection (lib/FormGuard.php). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS form_blocks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind VARCHAR(10) NOT NULL DEFAULT '',
    value VARCHAR(200) NOT NULL DEFAULT '',
    note VARCHAR(300) NOT NULL DEFAULT '',
    expires_at VARCHAR(32) NOT NULL DEFAULT '',
    created_by VARCHAR(160) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    hits INTEGER NOT NULL DEFAULT 0,
    last_hit_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS form_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    form VARCHAR(40) NOT NULL DEFAULT '',
    verdict VARCHAR(10) NOT NULL DEFAULT '',
    score INTEGER NOT NULL DEFAULT 0,
    reasons VARCHAR(500) NOT NULL DEFAULT '',
    ip VARCHAR(64) NOT NULL DEFAULT '',
    country VARCHAR(4) NOT NULL DEFAULT '',
    email VARCHAR(254) NOT NULL DEFAULT '',
    name VARCHAR(120) NOT NULL DEFAULT '',
    text_hash VARCHAR(64) NOT NULL DEFAULT '',
    summary VARCHAR(400) NOT NULL DEFAULT '',
    payload TEXT,
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    released_at VARCHAR(32) NOT NULL DEFAULT '',
    released_by VARCHAR(160) NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS ix_form_blocks_kind ON form_blocks(kind, value);
CREATE INDEX IF NOT EXISTS ix_form_events_at ON form_events(created_at);
CREATE INDEX IF NOT EXISTS ix_form_events_ip ON form_events(ip, created_at);
CREATE INDEX IF NOT EXISTS ix_form_events_hash ON form_events(text_hash);
