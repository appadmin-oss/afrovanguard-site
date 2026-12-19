-- Daily Alignment and Cycles of Influence (ADR 0062, ADR 0063), framework sections 6 and 7.
-- lib/Alignment.php, lib/Cycles.php. Never edit: fix forward.

-- A version of a day's affirmation for one focus (an Aspirations category). Written by a person
-- or drafted by the AI, and approved by a second person, as the affirmations themselves are.
CREATE TABLE IF NOT EXISTS alignment_variants (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    affirmation_id INTEGER NOT NULL,
    focus VARCHAR(16) NOT NULL DEFAULT '',
    body VARCHAR(1200) NOT NULL DEFAULT '',
    reflection VARCHAR(400) NOT NULL DEFAULT '',
    action VARCHAR(400) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'draft',
    source VARCHAR(12) NOT NULL DEFAULT 'person',
    created_by VARCHAR(160) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    approved_by VARCHAR(160) NOT NULL DEFAULT '',
    approved_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS ix_alignment_variants ON alignment_variants(affirmation_id, focus, status);

-- "I affirm. I act. I grow.": a member's acknowledgement of a day, with the action they will take.
CREATE TABLE IF NOT EXISTS alignment_acks (
    user_id INTEGER NOT NULL,
    day VARCHAR(10) NOT NULL,
    focus VARCHAR(16) NOT NULL DEFAULT '',
    my_action VARCHAR(300) NOT NULL DEFAULT '',
    acked_at VARCHAR(32) NOT NULL DEFAULT '',
    PRIMARY KEY (user_id, day)
);

-- The week's reflection: the member's own words, read by nobody else.
CREATE TABLE IF NOT EXISTS alignment_reflections (
    user_id INTEGER NOT NULL,
    week VARCHAR(10) NOT NULL,
    body VARCHAR(1500) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT '',
    PRIMARY KEY (user_id, week)
);

-- A Cycle of Influence: a development community formed around a shared area of growth.
CREATE TABLE IF NOT EXISTS cycles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(120) NOT NULL DEFAULT '',
    category VARCHAR(16) NOT NULL DEFAULT '',
    purpose VARCHAR(600) NOT NULL DEFAULT '',
    objectives VARCHAR(1500) NOT NULL DEFAULT '',
    resources VARCHAR(1500) NOT NULL DEFAULT '',
    meets VARCHAR(160) NOT NULL DEFAULT '',
    coordinator_id INTEGER NOT NULL DEFAULT 0,
    status VARCHAR(12) NOT NULL DEFAULT 'forming',
    outcome VARCHAR(1500) NOT NULL DEFAULT '',
    created_by VARCHAR(160) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT '',
    closed_on VARCHAR(10) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS cycle_members (
    cycle_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'invited',
    invited_at VARCHAR(32) NOT NULL DEFAULT '',
    joined_at VARCHAR(32) NOT NULL DEFAULT '',
    left_at VARCHAR(32) NOT NULL DEFAULT '',
    PRIMARY KEY (cycle_id, user_id)
);
CREATE INDEX IF NOT EXISTS ix_cycle_members_user ON cycle_members(user_id, status);

-- What a cycle does: meetings, assignments, reading, progress notes and outcomes.
CREATE TABLE IF NOT EXISTS cycle_activities (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cycle_id INTEGER NOT NULL,
    kind VARCHAR(12) NOT NULL DEFAULT 'progress',
    title VARCHAR(160) NOT NULL DEFAULT '',
    body VARCHAR(1500) NOT NULL DEFAULT '',
    on_day VARCHAR(10) NOT NULL DEFAULT '',
    by_uid INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS ix_cycle_activities ON cycle_activities(cycle_id, on_day);
