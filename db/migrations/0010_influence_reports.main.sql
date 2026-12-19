-- Influence Reports, written together (lib/InfluenceReports.php, ADR 0017). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS influence_reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id INTEGER NOT NULL DEFAULT 0,
    lead_id INTEGER NOT NULL DEFAULT 0,
    circle_id INTEGER NOT NULL DEFAULT 0,
    session_id VARCHAR(24) NOT NULL DEFAULT '',
    session_label VARCHAR(120) NOT NULL DEFAULT '',
    period_from VARCHAR(10) NOT NULL DEFAULT '',
    period_to VARCHAR(10) NOT NULL DEFAULT '',
    status VARCHAR(10) NOT NULL DEFAULT 'draft',
    facts_json TEXT,
    member_reflection TEXT,
    member_values_json TEXT,
    lead_assessment TEXT,
    lead_values_json TEXT,
    recommendation VARCHAR(12) NOT NULL DEFAULT '',
    review_ends_at VARCHAR(32) NOT NULL DEFAULT '',
    finalised_at VARCHAR(32) NOT NULL DEFAULT '',
    finalised_how VARCHAR(12) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_ireport_member_session ON influence_reports(member_id, session_id);
CREATE INDEX IF NOT EXISTS ix_ireport_lead ON influence_reports(lead_id, status);

CREATE TABLE IF NOT EXISTS influence_report_witness (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    report_id INTEGER NOT NULL DEFAULT 0,
    author_id INTEGER NOT NULL DEFAULT 0,
    body TEXT,
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_ireport_witness ON influence_report_witness(report_id, author_id);

CREATE TABLE IF NOT EXISTS influence_report_thread (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    report_id INTEGER NOT NULL DEFAULT 0,
    author_id INTEGER NOT NULL DEFAULT 0,
    author_label VARCHAR(191) NOT NULL DEFAULT '',
    kind VARCHAR(12) NOT NULL DEFAULT 'comment',
    body TEXT,
    resolved_at VARCHAR(32) NOT NULL DEFAULT '',
    resolved_by VARCHAR(191) NOT NULL DEFAULT '',
    resolution VARCHAR(1200) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS ix_ireport_thread ON influence_report_thread(report_id, id);
