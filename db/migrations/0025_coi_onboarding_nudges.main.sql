-- Weekly reminders for a circle member's next onboarding step (lib/CoiOnboarding.php, ADR 0039). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS coi_onboarding_nudges (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    step VARCHAR(16) NOT NULL DEFAULT '',
    sent_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_coi_onboarding_nudges_user ON coi_onboarding_nudges(user_id);
