-- What a member picks when they join, for staff to confirm (lib/MemberPicks.php, ADR 0079):
-- a role from the roles directory, the project they volunteer for in a programme session,
-- and any project idea they propose. Never edit: fix forward.

CREATE TABLE IF NOT EXISTS member_role_picks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL DEFAULT 0,
    role_key VARCHAR(60) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    decided_by VARCHAR(191) NOT NULL DEFAULT '',
    decided_at VARCHAR(32) NOT NULL DEFAULT '',
    reason VARCHAR(300) NOT NULL DEFAULT '',
    appointment_id INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS ix_member_role_picks_user ON member_role_picks(user_id);

CREATE TABLE IF NOT EXISTS member_project_picks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL DEFAULT 0,
    project_id INTEGER NOT NULL DEFAULT 0,
    session_key VARCHAR(60) NOT NULL DEFAULT '',
    session_label VARCHAR(120) NOT NULL DEFAULT '',
    session_end VARCHAR(10) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    decided_by VARCHAR(191) NOT NULL DEFAULT '',
    decided_at VARCHAR(32) NOT NULL DEFAULT '',
    reason VARCHAR(300) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS ix_member_project_picks_user ON member_project_picks(user_id);

CREATE TABLE IF NOT EXISTS member_project_ideas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL DEFAULT 0,
    title VARCHAR(120) NOT NULL DEFAULT '',
    summary VARCHAR(1000) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT 'new',
    decided_by VARCHAR(191) NOT NULL DEFAULT '',
    decided_at VARCHAR(32) NOT NULL DEFAULT '',
    reason VARCHAR(300) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS ix_member_project_ideas_user ON member_project_ideas(user_id);
