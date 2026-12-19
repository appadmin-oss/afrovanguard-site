-- The hero at the top of each expression's page (/projects/<slug>/), as management staff set it in
-- the Studio: its photo, headline and intro. A column left '' falls back to
-- the expression's default (lib/projects_content.php, lib/ExpressionHero.php, ADR 0077).
-- Never edit: fix forward.

CREATE TABLE IF NOT EXISTS expression_hero (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug VARCHAR(40) NOT NULL DEFAULT '',
    image VARCHAR(500) NOT NULL DEFAULT '',
    headline VARCHAR(200) NOT NULL DEFAULT '',
    intro VARCHAR(500) NOT NULL DEFAULT '',
    set_by VARCHAR(191) NOT NULL DEFAULT '',
    set_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_expression_hero ON expression_hero(slug);
