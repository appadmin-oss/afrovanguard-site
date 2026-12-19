-- Who works at CACENTRE day to day (lib/CacOnsite.php, ADR 0080). Only they are given
-- CACENTRE work. A row is a staff decision: 'on' marks a person on site, 'off' keeps a
-- person off even when the gate sees them often. No row means the gate decides.
-- Never edit: fix forward.

CREATE TABLE IF NOT EXISTS member_cac_onsite (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    mode VARCHAR(8) NOT NULL DEFAULT 'on',
    note VARCHAR(300) NOT NULL DEFAULT '',
    set_by VARCHAR(191) NOT NULL DEFAULT '',
    set_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_member_cac_onsite ON member_cac_onsite(user_id);
