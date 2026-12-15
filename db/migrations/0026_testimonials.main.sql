-- Testimonies (to Afrovanguard, or to a person on the People page) and the homepage wall's pictures (lib/Testimonials.php, ADR 0039). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS testimonials (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    target VARCHAR(10) NOT NULL DEFAULT 'org',
    team_id INTEGER NOT NULL DEFAULT 0,
    author_name VARCHAR(80) NOT NULL DEFAULT '',
    author_email VARCHAR(191) NOT NULL DEFAULT '',
    author_line VARCHAR(80) NOT NULL DEFAULT '',
    relation VARCHAR(20) NOT NULL DEFAULT 'other',
    body TEXT NOT NULL,
    rating INTEGER NOT NULL DEFAULT 0,
    photo_url VARCHAR(500) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'pending',
    ai_verdict VARCHAR(8) NOT NULL DEFAULT 'none',
    ai_notes VARCHAR(500) NOT NULL DEFAULT '',
    guard VARCHAR(10) NOT NULL DEFAULT '',
    featured INTEGER NOT NULL DEFAULT 0,
    owner_hidden INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    published_at VARCHAR(32) NOT NULL DEFAULT '',
    decided_by VARCHAR(191) NOT NULL DEFAULT '',
    decided_at VARCHAR(32) NOT NULL DEFAULT '',
    decide_note VARCHAR(300) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_testimonials_target ON testimonials(target, team_id, status);
CREATE INDEX IF NOT EXISTS idx_testimonials_status ON testimonials(status, created_at);
CREATE INDEX IF NOT EXISTS idx_testimonials_author ON testimonials(author_email);

CREATE TABLE IF NOT EXISTS wall_pictures (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    url VARCHAR(500) NOT NULL DEFAULT '',
    caption VARCHAR(160) NOT NULL DEFAULT '',
    sort INTEGER NOT NULL DEFAULT 0,
    added_by VARCHAR(191) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
