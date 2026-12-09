-- Influence Sessions (lib/CircleSessions.php, ADR 0014). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS circle_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    circle_id INTEGER NOT NULL DEFAULT 0,
    lead_id INTEGER NOT NULL DEFAULT 0,
    scheduled_at VARCHAR(32) NOT NULL DEFAULT '',
    duration_min INTEGER NOT NULL DEFAULT 60,
    subject_id INTEGER NOT NULL DEFAULT 0,
    subject VARCHAR(200) NOT NULL DEFAULT '',
    dilemma VARCHAR(1000) NOT NULL DEFAULT '',
    meet_url VARCHAR(400) NOT NULL DEFAULT '',
    google_event_id VARCHAR(128) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'scheduled',
    nudged_at VARCHAR(32) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    held_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS circle_subjects (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title VARCHAR(200) NOT NULL DEFAULT '',
    value_name VARCHAR(60) NOT NULL DEFAULT '',
    prompt VARCHAR(1000) NOT NULL DEFAULT '',
    practice VARCHAR(600) NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1,
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS circle_checkins (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    commitment_id INTEGER NOT NULL DEFAULT 0,
    partner_id INTEGER NOT NULL DEFAULT 0,
    note VARCHAR(400) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS ix_csess_circle ON circle_sessions(circle_id, scheduled_at);
CREATE INDEX IF NOT EXISTS ix_ccheck_commit ON circle_checkins(commitment_id);
