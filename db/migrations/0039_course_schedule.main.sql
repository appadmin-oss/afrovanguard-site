-- When an Academy course is available (lib/CourseSchedule.php, ADR 0077): the people who
-- asked to be told when enrolment opens. The four date columns on courses are added by
-- 0039_course_schedule.php. Never edit: fix forward.

CREATE TABLE IF NOT EXISTS course_interest (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    notified_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_course_interest ON course_interest(course_id, user_id);
