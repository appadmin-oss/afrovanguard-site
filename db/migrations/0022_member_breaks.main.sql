-- Members taking a break (lib/MemberBreak.php, ADR 0034). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS member_breaks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    source VARCHAR(8) NOT NULL DEFAULT 'self',
    starts_on VARCHAR(10) NOT NULL DEFAULT '',
    until_on VARCHAR(10) NOT NULL DEFAULT '',
    ended_on VARCHAR(10) NOT NULL DEFAULT '',
    note VARCHAR(300) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_member_breaks_user ON member_breaks(user_id);
CREATE TABLE IF NOT EXISTS member_break_warnings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    idle_since VARCHAR(10) NOT NULL DEFAULT '',
    sent_on VARCHAR(10) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_member_break_warnings ON member_break_warnings(user_id, idle_since);
