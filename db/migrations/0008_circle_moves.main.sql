-- Circle move requests (lib/Circles.php, ADR 0015). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS circle_move_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL DEFAULT 0,
    circle_id INTEGER NOT NULL DEFAULT 0,
    reason VARCHAR(600) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'open',
    note VARCHAR(400) NOT NULL DEFAULT '',
    closed_by VARCHAR(191) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    closed_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS ix_circle_moves ON circle_move_requests(status, user_id);
