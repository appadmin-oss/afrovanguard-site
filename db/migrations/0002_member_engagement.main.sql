-- Member engagement (lib/Engage.php). Never edit: fix forward with a new migration.

CREATE TABLE IF NOT EXISTS engage_affirmations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    body TEXT NOT NULL,
    card_url VARCHAR(500) NOT NULL DEFAULT '',
    publish_on VARCHAR(10) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'draft',
    used_on VARCHAR(10) NOT NULL DEFAULT '',
    created_by VARCHAR(160) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    approved_by VARCHAR(160) NOT NULL DEFAULT '',
    approved_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS engage_editions (
    day VARCHAR(10) PRIMARY KEY,
    affirmation_id INTEGER NOT NULL DEFAULT 0,
    source VARCHAR(12) NOT NULL DEFAULT '',
    published_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS engage_digests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    week VARCHAR(10) NOT NULL DEFAULT '',
    subject VARCHAR(200) NOT NULL DEFAULT '',
    intro TEXT,
    sections TEXT,
    status VARCHAR(12) NOT NULL DEFAULT 'draft',
    built_at VARCHAR(32) NOT NULL DEFAULT '',
    approved_by VARCHAR(160) NOT NULL DEFAULT '',
    approved_at VARCHAR(32) NOT NULL DEFAULT '',
    sent_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS engage_sends (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind VARCHAR(16) NOT NULL DEFAULT '',
    ref VARCHAR(40) NOT NULL DEFAULT '',
    user_id INTEGER NOT NULL DEFAULT 0,
    channel VARCHAR(12) NOT NULL DEFAULT '',
    ok INTEGER NOT NULL DEFAULT 0,
    provider VARCHAR(20) NOT NULL DEFAULT '',
    error VARCHAR(300) NOT NULL DEFAULT '',
    sent_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_digests_week ON engage_digests(week);
CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_sends_once ON engage_sends(kind, ref, user_id, channel);
CREATE INDEX IF NOT EXISTS ix_engage_sends_at ON engage_sends(sent_at);
CREATE INDEX IF NOT EXISTS ix_engage_affirm_day ON engage_affirmations(status, publish_on);
