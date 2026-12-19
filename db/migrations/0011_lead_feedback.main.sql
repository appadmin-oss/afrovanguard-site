-- Confidential feedback on Circle Leads (lib/LeadFeedback.php, ADR 0018). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS lead_feedback (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    lead_id INTEGER NOT NULL DEFAULT 0,
    circle_id INTEGER NOT NULL DEFAULT 0,
    member_id INTEGER NOT NULL DEFAULT 0,
    session_id VARCHAR(24) NOT NULL DEFAULT '',
    session_label VARCHAR(120) NOT NULL DEFAULT '',
    closes_on VARCHAR(10) NOT NULL DEFAULT '',
    answers_json VARCHAR(400) NOT NULL DEFAULT '',
    comment TEXT,
    comment_status VARCHAR(10) NOT NULL DEFAULT 'none',
    hide_reason VARCHAR(16) NOT NULL DEFAULT '',
    moderated_by VARCHAR(191) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_leadfb_member ON lead_feedback(member_id, lead_id, session_id);

CREATE INDEX IF NOT EXISTS ix_leadfb_lead ON lead_feedback(lead_id, session_id);

CREATE INDEX IF NOT EXISTS ix_leadfb_comment ON lead_feedback(comment_status);
