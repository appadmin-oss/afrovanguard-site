-- "Give an amount, we place it" (lib/GivePlace.php, ADR 0021). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS av_give_plans (
  reference   VARCHAR(80) NOT NULL PRIMARY KEY,
  mode        VARCHAR(8) NOT NULL DEFAULT 'place',
  only_key    VARCHAR(40) NOT NULL DEFAULT '',
  amount_ngn  INTEGER NOT NULL DEFAULT 0,
  lines_json  TEXT,
  campaign    VARCHAR(64) NOT NULL DEFAULT 'general',
  status      VARCHAR(12) NOT NULL DEFAULT 'held',
  paid_ngn    INTEGER NOT NULL DEFAULT 0,
  placed_ngn  INTEGER NOT NULL DEFAULT 0,
  created_at  VARCHAR(32) NOT NULL DEFAULT '',
  settled_at  VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS av_give_credits (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  reference   VARCHAR(80) NOT NULL DEFAULT '',
  target      VARCHAR(40) NOT NULL DEFAULT '',
  title       VARCHAR(191) NOT NULL DEFAULT '',
  amount_ngn  INTEGER NOT NULL DEFAULT 0,
  created_at  VARCHAR(32) NOT NULL DEFAULT ''
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_give_credit ON av_give_credits (reference, target);

CREATE INDEX IF NOT EXISTS idx_give_plan_status ON av_give_plans (status, created_at);
