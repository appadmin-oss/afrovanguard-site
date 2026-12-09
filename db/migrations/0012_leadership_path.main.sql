-- The Circle of Influence promotion path (lib/LeadershipPath.php, ADR 0019). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS circle_nominations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id INTEGER NOT NULL DEFAULT 0,
    lead_id INTEGER NOT NULL DEFAULT 0,
    circle_id INTEGER NOT NULL DEFAULT 0,
    from_level VARCHAR(8) NOT NULL DEFAULT '',
    to_level VARCHAR(8) NOT NULL DEFAULT '',
    report_id INTEGER NOT NULL DEFAULT 0,
    statement TEXT,
    status VARCHAR(12) NOT NULL DEFAULT 'open',
    reviewer_id INTEGER NOT NULL DEFAULT 0,
    assigned_by VARCHAR(191) NOT NULL DEFAULT '',
    verdict VARCHAR(10) NOT NULL DEFAULT '',
    review_note TEXT,
    reviewed_at VARCHAR(32) NOT NULL DEFAULT '',
    rec_id INTEGER NOT NULL DEFAULT 0,
    deployed_circle_id INTEGER NOT NULL DEFAULT 0,
    closed_note VARCHAR(400) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS ix_cnom_member ON circle_nominations(member_id, status);

CREATE INDEX IF NOT EXISTS ix_cnom_reviewer ON circle_nominations(reviewer_id, status);
