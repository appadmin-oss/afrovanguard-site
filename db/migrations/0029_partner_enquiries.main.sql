-- Partnership enquiries sent from /partner/, and what staff did with each (lib/Partnerships.php, ADR 0048). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS partner_enquiries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ref VARCHAR(20) NOT NULL DEFAULT '',
    org_name VARCHAR(160) NOT NULL DEFAULT '',
    org_kind VARCHAR(16) NOT NULL DEFAULT 'other',
    contact_name VARCHAR(80) NOT NULL DEFAULT '',
    contact_role VARCHAR(80) NOT NULL DEFAULT '',
    email VARCHAR(191) NOT NULL DEFAULT '',
    phone VARCHAR(40) NOT NULL DEFAULT '',
    website VARCHAR(200) NOT NULL DEFAULT '',
    initiative VARCHAR(24) NOT NULL DEFAULT 'any',
    kinds VARCHAR(120) NOT NULL DEFAULT '',
    message TEXT NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'new',
    guard VARCHAR(10) NOT NULL DEFAULT '',
    log TEXT,
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_partner_enq_status ON partner_enquiries(status, created_at);
CREATE INDEX IF NOT EXISTS idx_partner_enq_email ON partner_enquiries(email, created_at);
CREATE INDEX IF NOT EXISTS idx_partner_enq_ref ON partner_enquiries(ref);
