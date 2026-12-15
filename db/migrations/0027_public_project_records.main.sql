-- The public record of projects: a lead asks, staff publish; photos and documents shown only when a lead says so, with consent (lib/PublicProjects.php, ADR 0042). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS work_project_public (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    state VARCHAR(12) NOT NULL DEFAULT 'asked',
    asked_by INTEGER NOT NULL DEFAULT 0,
    asked_at VARCHAR(32) NOT NULL DEFAULT '',
    decided_by VARCHAR(191) NOT NULL DEFAULT '',
    decided_at VARCHAR(32) NOT NULL DEFAULT '',
    note VARCHAR(300) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_work_project_public ON work_project_public(project_id);
CREATE INDEX IF NOT EXISTS idx_work_project_public_state ON work_project_public(state);
CREATE TABLE IF NOT EXISTS work_evidence_public (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    evidence_id INTEGER NOT NULL,
    shown_by INTEGER NOT NULL DEFAULT 0,
    shown_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_work_evidence_public ON work_evidence_public(evidence_id);

-- The gallery's own albums: events, outreaches, get-togethers, made in the Studio (lib/Gallery.php, ADR 0042).
CREATE TABLE IF NOT EXISTS gallery_albums (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug VARCHAR(80) NOT NULL DEFAULT '',
    title VARCHAR(120) NOT NULL DEFAULT '',
    blurb VARCHAR(500) NOT NULL DEFAULT '',
    initiative VARCHAR(40) NOT NULL DEFAULT '',
    taken_on VARCHAR(10) NOT NULL DEFAULT '',
    place VARCHAR(120) NOT NULL DEFAULT '',
    hidden INTEGER NOT NULL DEFAULT 0,
    sort INTEGER NOT NULL DEFAULT 0,
    created_by VARCHAR(191) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_gallery_albums_slug ON gallery_albums(slug);
CREATE TABLE IF NOT EXISTS gallery_photos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    album_id INTEGER NOT NULL,
    url VARCHAR(500) NOT NULL DEFAULT '',
    caption VARCHAR(300) NOT NULL DEFAULT '',
    alt VARCHAR(300) NOT NULL DEFAULT '',
    sort INTEGER NOT NULL DEFAULT 0,
    added_by VARCHAR(191) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_gallery_photos_album ON gallery_photos(album_id, sort);
