-- Project events and collaborations (lib/ProjectActivity.php, ADR 0028 addendum). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS work_project_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    title VARCHAR(160) NOT NULL DEFAULT '',
    kind VARCHAR(20) NOT NULL DEFAULT 'other',
    on_date VARCHAR(10) NOT NULL DEFAULT '',
    place VARCHAR(160) NOT NULL DEFAULT '',
    summary TEXT NOT NULL DEFAULT '',
    attendance INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_work_project_events_project ON work_project_events(project_id);
CREATE TABLE IF NOT EXISTS work_project_partners (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    name VARCHAR(160) NOT NULL DEFAULT '',
    kind VARCHAR(20) NOT NULL DEFAULT 'organisation',
    contribution VARCHAR(300) NOT NULL DEFAULT '',
    url VARCHAR(500) NOT NULL DEFAULT '',
    added_by INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_work_project_partners_project ON work_project_partners(project_id);
