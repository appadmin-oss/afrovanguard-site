-- Evidence shows on a published record by default (lib/PublicProjects.php, ADR 0080). Never edit: fix forward.
-- A photo, document or link someone took off the public record stays off: the default never brings it back.
CREATE TABLE IF NOT EXISTS work_evidence_hidden (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    evidence_id INTEGER NOT NULL,
    hidden_by INTEGER NOT NULL DEFAULT 0,
    hidden_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_work_evidence_hidden ON work_evidence_hidden(evidence_id);
