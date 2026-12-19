-- A member's own goal, broken into dated steps with free resources (lib/GoalCoach.php, ADR 0079).
-- Never edit: fix forward.

CREATE TABLE IF NOT EXISTS aspiration_steps (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    aspiration_id INTEGER NOT NULL DEFAULT 0,
    user_id INTEGER NOT NULL DEFAULT 0,
    seq INTEGER NOT NULL DEFAULT 0,
    title VARCHAR(200) NOT NULL DEFAULT '',
    done_when VARCHAR(300) NOT NULL DEFAULT '',
    resource_label VARCHAR(120) NOT NULL DEFAULT '',
    resource_url VARCHAR(300) NOT NULL DEFAULT '',
    due_on VARCHAR(10) NOT NULL DEFAULT '',
    done_at VARCHAR(32) NOT NULL DEFAULT '',
    source VARCHAR(12) NOT NULL DEFAULT 'plan',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS ix_aspiration_steps_user ON aspiration_steps(user_id, done_at);
CREATE INDEX IF NOT EXISTS ix_aspiration_steps_asp ON aspiration_steps(aspiration_id);
