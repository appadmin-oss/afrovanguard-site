-- One logo per organisation, shown wherever it partners a project (lib/PartnerLogos.php, ADR 0082).
CREATE TABLE IF NOT EXISTS partner_logos (
    name_key   VARCHAR(190) NOT NULL PRIMARY KEY,
    name       VARCHAR(190) NOT NULL,
    url        VARCHAR(2048) NOT NULL,
    set_by     VARCHAR(190) NOT NULL DEFAULT '',
    set_at     VARCHAR(19) NOT NULL DEFAULT ''
);
