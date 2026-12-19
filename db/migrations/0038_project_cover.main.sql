-- A project's cover photo, set by management staff in the Studio, shown wherever the
-- project is listed with the events (lib/ProjectCalendar.php, ADR 0076). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS work_project_cover (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    url VARCHAR(500) NOT NULL DEFAULT '',
    set_by VARCHAR(191) NOT NULL DEFAULT '',
    set_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_work_project_cover ON work_project_cover(project_id);
