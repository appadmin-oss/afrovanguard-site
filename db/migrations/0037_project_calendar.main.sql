-- Projects whose dates staff have announced on the public calendar before the project has a
-- public record (lib/ProjectCalendar.php, ADR 0074). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS work_project_calendar (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    shown_by VARCHAR(191) NOT NULL DEFAULT '',
    shown_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_work_project_calendar ON work_project_calendar(project_id);
