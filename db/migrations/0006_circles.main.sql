-- Circles of Influence (lib/Circles.php, ADR 0013). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS circles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(120) NOT NULL DEFAULT '',
    lead_id INTEGER NOT NULL DEFAULT 0,
    level VARCHAR(8) NOT NULL DEFAULT '',
    segment VARCHAR(12) NOT NULL DEFAULT 'org',
    focus VARCHAR(255) NOT NULL DEFAULT '',
    meets VARCHAR(120) NOT NULL DEFAULT '',
    about TEXT,
    status VARCHAR(12) NOT NULL DEFAULT 'open',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    closed_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS circle_members (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    circle_id INTEGER NOT NULL DEFAULT 0,
    user_id INTEGER NOT NULL DEFAULT 0,
    status VARCHAR(12) NOT NULL DEFAULT 'pending',
    note VARCHAR(600) NOT NULL DEFAULT '',
    mentorship_id INTEGER NOT NULL DEFAULT 0,
    pair_no INTEGER NOT NULL DEFAULT 0,
    pair_set_by_lead INTEGER NOT NULL DEFAULT 0,
    reason VARCHAR(400) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    joined_at VARCHAR(32) NOT NULL DEFAULT '',
    left_at VARCHAR(32) NOT NULL DEFAULT ''
);

-- A place in a circle is a mentorship: the row carries the circle's id.
CREATE TABLE IF NOT EXISTS mentorships (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            mentor_id INTEGER NOT NULL,
            mentee_id INTEGER NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            message TEXT NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        , segment VARCHAR(12) NOT NULL DEFAULT 'org', cohort_id INTEGER NOT NULL DEFAULT 0, programme VARCHAR(160) NOT NULL DEFAULT '', origin VARCHAR(12) NOT NULL DEFAULT 'request', goals TEXT NOT NULL DEFAULT '', kind VARCHAR(12) NOT NULL DEFAULT 'academy', stage INTEGER NOT NULL DEFAULT 1, track VARCHAR(80) NOT NULL DEFAULT '', started_at VARCHAR(32) NOT NULL DEFAULT '', ends_at VARCHAR(32) NOT NULL DEFAULT '', close_steps VARCHAR(48) NOT NULL DEFAULT '', close_told_at VARCHAR(32) NOT NULL DEFAULT '', circle_id INTEGER NOT NULL DEFAULT 0);

CREATE INDEX IF NOT EXISTS ix_circles_lead ON circles(lead_id, status);
CREATE INDEX IF NOT EXISTS ix_circle_members_circle ON circle_members(circle_id, status);
CREATE INDEX IF NOT EXISTS ix_circle_members_user ON circle_members(user_id, status);
CREATE INDEX IF NOT EXISTS ix_mentorships_circle ON mentorships(circle_id);
