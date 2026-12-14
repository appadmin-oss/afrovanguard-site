-- Meeting diaries from Claude: diaries, attendance, quarterly commitment certificates, and the OAuth server for MCP clients (lib/MeetingDiary.php, lib/McpOAuth.php, ADR 0024). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS meeting_diaries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    entry_id INTEGER NOT NULL DEFAULT 0,
    poster_id INTEGER NOT NULL DEFAULT 0,
    title VARCHAR(160) NOT NULL DEFAULT '',
    held_on VARCHAR(10) NOT NULL DEFAULT '',
    starts_at VARCHAR(5) NOT NULL DEFAULT '',
    summary TEXT NOT NULL DEFAULT '',
    decisions TEXT NOT NULL DEFAULT '',
    actions TEXT NOT NULL DEFAULT '',
    source VARCHAR(200) NOT NULL DEFAULT '',
    via VARCHAR(16) NOT NULL DEFAULT '',
    client VARCHAR(120) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_meeting_diaries_held ON meeting_diaries(held_on);
CREATE TABLE IF NOT EXISTS meeting_diary_attendance (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    diary_id INTEGER NOT NULL DEFAULT 0,
    member_id INTEGER NOT NULL DEFAULT 0,
    name VARCHAR(160) NOT NULL DEFAULT '',
    email VARCHAR(191) NOT NULL DEFAULT '',
    matched_by VARCHAR(8) NOT NULL DEFAULT '',
    on_time INTEGER NOT NULL DEFAULT 1,
    counted INTEGER NOT NULL DEFAULT 0,
    recorded_by INTEGER NOT NULL DEFAULT 0,
    recorded_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_mda_diary ON meeting_diary_attendance(diary_id);
CREATE INDEX IF NOT EXISTS idx_mda_member ON meeting_diary_attendance(member_id);
CREATE TABLE IF NOT EXISTS commitment_certificates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL DEFAULT 0,
    quarter VARCHAR(7) NOT NULL DEFAULT '',
    serial VARCHAR(40) NOT NULL DEFAULT '',
    commitment_pct INTEGER NOT NULL DEFAULT 0,
    cpi INTEGER NOT NULL DEFAULT 0,
    detail TEXT NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'valid',
    issued_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_commit_cert ON commitment_certificates(user_id, quarter);
CREATE UNIQUE INDEX IF NOT EXISTS uq_commit_cert_serial ON commitment_certificates(serial);

CREATE TABLE IF NOT EXISTS oauth_clients (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    client_id VARCHAR(64) NOT NULL DEFAULT '',
    client_name VARCHAR(120) NOT NULL DEFAULT '',
    redirect_uris TEXT NOT NULL DEFAULT '',
    created_ip VARCHAR(64) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_oauth_clients ON oauth_clients(client_id);
CREATE TABLE IF NOT EXISTS oauth_codes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code_hash VARCHAR(64) NOT NULL DEFAULT '',
    client_id VARCHAR(64) NOT NULL DEFAULT '',
    user_id INTEGER NOT NULL DEFAULT 0,
    redirect_uri TEXT NOT NULL DEFAULT '',
    code_challenge VARCHAR(128) NOT NULL DEFAULT '',
    scope VARCHAR(120) NOT NULL DEFAULT '',
    used INTEGER NOT NULL DEFAULT 0,
    expires_at VARCHAR(32) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_oauth_codes ON oauth_codes(code_hash);
CREATE TABLE IF NOT EXISTS oauth_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    access_hash VARCHAR(64) NOT NULL DEFAULT '',
    refresh_hash VARCHAR(64) NOT NULL DEFAULT '',
    client_id VARCHAR(64) NOT NULL DEFAULT '',
    user_id INTEGER NOT NULL DEFAULT 0,
    scope VARCHAR(120) NOT NULL DEFAULT '',
    access_expires VARCHAR(32) NOT NULL DEFAULT '',
    refresh_expires VARCHAR(32) NOT NULL DEFAULT '',
    revoked INTEGER NOT NULL DEFAULT 0,
    last_used VARCHAR(32) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_oauth_tokens_access ON oauth_tokens(access_hash);
CREATE INDEX IF NOT EXISTS idx_oauth_tokens_refresh ON oauth_tokens(refresh_hash);
