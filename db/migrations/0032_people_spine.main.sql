-- The people spine (ADR 0060): who holds which appointment and reports to whom, one membership
-- status worked out from one rule, members' own goals for the year, and the profile details the
-- framework asks for. lib/Appointments.php, lib/MemberStatus.php, lib/Aspirations.php,
-- lib/MemberDetails.php. Never edit: fix forward.

CREATE TABLE IF NOT EXISTS appointments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    department VARCHAR(24) NOT NULL DEFAULT '',
    project_id INTEGER NOT NULL DEFAULT 0,
    title VARCHAR(120) NOT NULL DEFAULT '',
    kind VARCHAR(16) NOT NULL DEFAULT 'volunteer',
    reports_to INTEGER NOT NULL DEFAULT 0,
    duties VARCHAR(1000) NOT NULL DEFAULT '',
    starts_on VARCHAR(10) NOT NULL DEFAULT '',
    ends_on VARCHAR(10) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'active',
    ended_on VARCHAR(10) NOT NULL DEFAULT '',
    end_reason VARCHAR(300) NOT NULL DEFAULT '',
    source VARCHAR(40) NOT NULL DEFAULT 'studio',
    appointed_by VARCHAR(191) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS member_status (
    user_id INTEGER PRIMARY KEY,
    status VARCHAR(12) NOT NULL DEFAULT 'active',
    since VARCHAR(10) NOT NULL DEFAULT '',
    manual INTEGER NOT NULL DEFAULT 0,
    note VARCHAR(300) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS member_status_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    from_status VARCHAR(12) NOT NULL DEFAULT '',
    to_status VARCHAR(12) NOT NULL DEFAULT '',
    day VARCHAR(10) NOT NULL DEFAULT '',
    by_who VARCHAR(191) NOT NULL DEFAULT '',
    note VARCHAR(300) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS aspirations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    year INTEGER NOT NULL DEFAULT 0,
    category VARCHAR(16) NOT NULL DEFAULT '',
    text VARCHAR(600) NOT NULL DEFAULT '',
    share VARCHAR(12) NOT NULL DEFAULT 'private',
    status VARCHAR(12) NOT NULL DEFAULT 'open',
    progress VARCHAR(600) NOT NULL DEFAULT '',
    reviewed_at VARCHAR(32) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS member_details (
    user_id INTEGER PRIMARY KEY,
    education VARCHAR(300) NOT NULL DEFAULT '',
    days VARCHAR(40) NOT NULL DEFAULT '',
    hours VARCHAR(12) NOT NULL DEFAULT '',
    mode VARCHAR(12) NOT NULL DEFAULT '',
    history VARCHAR(600) NOT NULL DEFAULT '',
    birthday_show VARCHAR(12) NOT NULL DEFAULT 'office',
    consent_version VARCHAR(12) NOT NULL DEFAULT '',
    consent_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS member_tags (
    user_id INTEGER NOT NULL,
    kind VARCHAR(10) NOT NULL DEFAULT 'skill',
    tag VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS idx_appointments_user ON appointments (user_id, status);
CREATE INDEX IF NOT EXISTS idx_appointments_unit ON appointments (department, project_id, status);
CREATE INDEX IF NOT EXISTS idx_appointments_boss ON appointments (reports_to, status);
CREATE INDEX IF NOT EXISTS idx_appointments_source ON appointments (source);
CREATE INDEX IF NOT EXISTS idx_member_status_log_user ON member_status_log (user_id, day);
CREATE INDEX IF NOT EXISTS idx_aspirations_user ON aspirations (user_id, year);
CREATE UNIQUE INDEX IF NOT EXISTS uq_member_tags ON member_tags (user_id, kind, tag);
CREATE INDEX IF NOT EXISTS idx_member_tags_tag ON member_tags (kind, tag)
