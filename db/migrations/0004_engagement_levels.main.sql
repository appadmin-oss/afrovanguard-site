-- Member messages, part two (lib/EngageLevels.php, EngageLists.php, EngageBroadcasts.php, EngageGuard.php). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS engage_signals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL DEFAULT 0,
    kind VARCHAR(12) NOT NULL DEFAULT '',
    ref VARCHAR(60) NOT NULL DEFAULT '',
    day VARCHAR(10) NOT NULL DEFAULT '',
    at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS engage_levels (
    user_id INTEGER PRIMARY KEY,
    level VARCHAR(12) NOT NULL DEFAULT 'active',
    score30 INTEGER NOT NULL DEFAULT 0,
    score90 INTEGER NOT NULL DEFAULT 0,
    last_active VARCHAR(10) NOT NULL DEFAULT '',
    best_hour INTEGER NOT NULL DEFAULT -1,
    since VARCHAR(10) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS engage_lists (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(80) NOT NULL DEFAULT '',
    description VARCHAR(300) NOT NULL DEFAULT '',
    rules TEXT,
    include_ids TEXT,
    exclude_ids TEXT,
    created_by VARCHAR(160) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS engage_broadcasts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title VARCHAR(140) NOT NULL DEFAULT '',
    body TEXT,
    sms_body VARCHAR(480) NOT NULL DEFAULT '',
    url VARCHAR(500) NOT NULL DEFAULT '',
    cta VARCHAR(60) NOT NULL DEFAULT '',
    list_id INTEGER NOT NULL DEFAULT 0,
    channels VARCHAR(60) NOT NULL DEFAULT 'portal,email',
    send_on VARCHAR(10) NOT NULL DEFAULT '',
    send_at VARCHAR(5) NOT NULL DEFAULT '09:00',
    zone VARCHAR(8) NOT NULL DEFAULT 'member',
    personalise INTEGER NOT NULL DEFAULT 1,
    season VARCHAR(30) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'draft',
    created_by VARCHAR(160) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    approved_by VARCHAR(160) NOT NULL DEFAULT '',
    approved_at VARCHAR(32) NOT NULL DEFAULT '',
    sent_count INTEGER NOT NULL DEFAULT 0,
    finished_at VARCHAR(32) NOT NULL DEFAULT ''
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
    sent_at VARCHAR(32) NOT NULL DEFAULT '',
    attempts INTEGER NOT NULL DEFAULT 0,
    retry_at VARCHAR(32) NOT NULL DEFAULT '',
    code VARCHAR(16) NOT NULL DEFAULT '',
    payload TEXT
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_signals_once ON engage_signals(user_id, kind, ref, day);
CREATE INDEX IF NOT EXISTS ix_engage_signals_day ON engage_signals(day);
CREATE INDEX IF NOT EXISTS ix_engage_bcast_status ON engage_broadcasts(status, send_on);
CREATE INDEX IF NOT EXISTS ix_engage_sends_user ON engage_sends(user_id, channel, sent_at);
