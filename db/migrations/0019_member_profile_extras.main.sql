-- Pictures a member adds to their own People profile (lib/ProfileGallery.php, ADR 0029). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS team_pictures (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    team_id INTEGER NOT NULL,
    url VARCHAR(500) NOT NULL DEFAULT '',
    caption VARCHAR(200) NOT NULL DEFAULT '',
    added_by VARCHAR(190) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_team_pictures_team ON team_pictures(team_id);
