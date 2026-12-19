-- Territories and the Influence Journal (lib/InfluenceJournal.php, ADR 0016). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS member_territories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL DEFAULT 0,
    territory VARCHAR(16) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_member_territory ON member_territories(user_id, territory);

CREATE TABLE IF NOT EXISTS influence_journal (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    author_id INTEGER NOT NULL DEFAULT 0,
    kind VARCHAR(12) NOT NULL DEFAULT 'private',
    lead_id INTEGER NOT NULL DEFAULT 0,
    territory VARCHAR(16) NOT NULL DEFAULT '',
    commitment_id INTEGER NOT NULL DEFAULT 0,
    body TEXT NOT NULL,
    consent_at VARCHAR(32) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS ix_ijournal_author ON influence_journal(author_id, created_at);
CREATE INDEX IF NOT EXISTS ix_ijournal_lead ON influence_journal(lead_id, kind);
