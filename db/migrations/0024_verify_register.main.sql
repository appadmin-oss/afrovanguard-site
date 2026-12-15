-- Letters and papers from any issuer, checked at verify.afrovanguard.org.ng (lib/VerifyHub.php, ADR 0038). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS verify_documents (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    serial VARCHAR(24) NOT NULL,
    issuer VARCHAR(20) NOT NULL DEFAULT 'afrovanguard',
    kind VARCHAR(20) NOT NULL DEFAULT 'letter',
    title VARCHAR(160) NOT NULL DEFAULT '',
    holder VARCHAR(120) NOT NULL DEFAULT '',
    holder_email VARCHAR(160) NOT NULL DEFAULT '',
    reference VARCHAR(80) NOT NULL DEFAULT '',
    issued_on VARCHAR(10) NOT NULL DEFAULT '',
    signed_by VARCHAR(120) NOT NULL DEFAULT '',
    note VARCHAR(500) NOT NULL DEFAULT '',
    status VARCHAR(10) NOT NULL DEFAULT 'valid',
    created_by VARCHAR(191) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    revoked_by VARCHAR(191) NOT NULL DEFAULT '',
    revoked_at VARCHAR(32) NOT NULL DEFAULT '',
    revoke_reason VARCHAR(300) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_verify_documents_serial ON verify_documents(serial);
CREATE INDEX IF NOT EXISTS idx_verify_documents_holder ON verify_documents(holder);
