-- Who made a face template (the member, or an admin with photos of them) and what the admin said the member agreed to (lib/FaceMatch.php, ADR 0028 addendum). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS face_enrolments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    descriptor TEXT NOT NULL DEFAULT '',
    model VARCHAR(40) NOT NULL DEFAULT '',
    consent_text VARCHAR(600) NOT NULL DEFAULT '',
    consented_at VARCHAR(32) NOT NULL DEFAULT '',
    added_by VARCHAR(190) NOT NULL DEFAULT '',
    basis VARCHAR(300) NOT NULL DEFAULT ''
);
