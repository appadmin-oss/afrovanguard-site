-- Volunteer reference letters, issued after the member's record is checked (lib/ReferenceLetters.php, ADR 0036). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS reference_letters (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    serial VARCHAR(24) NOT NULL,
    addressed_to VARCHAR(160) NOT NULL DEFAULT '',
    purpose VARCHAR(300) NOT NULL DEFAULT '',
    record TEXT,
    meets INTEGER NOT NULL DEFAULT 0,
    reason VARCHAR(480) NOT NULL DEFAULT '',
    issued_by VARCHAR(191) NOT NULL DEFAULT '',
    issued_at VARCHAR(32) NOT NULL DEFAULT '',
    status VARCHAR(10) NOT NULL DEFAULT 'valid',
    revoked_by VARCHAR(191) NOT NULL DEFAULT '',
    revoked_at VARCHAR(32) NOT NULL DEFAULT '',
    revoke_reason VARCHAR(300) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_reference_letters_serial ON reference_letters(serial);
CREATE INDEX IF NOT EXISTS idx_reference_letters_user ON reference_letters(user_id);
