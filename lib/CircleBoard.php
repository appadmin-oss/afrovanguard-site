<?php
/**
 * lib/CircleBoard.php — the circle's own board, between sessions (ADR 0098).
 *
 * The welcome (lib/CoiCharter.php) promises a circle that rallies support,
 * passes on opportunities and shares what it learns. Before this a circle
 * could only do that in its weekly session. Three kinds of post:
 *
 *   support      Ask for support      (Communal resilience)
 *   opportunity  Share an opportunity (Opportunity multiplication)
 *   lesson       Share a lesson       (Collective intelligence)
 *
 * The rules:
 *   · Only the circle sees it: its active members and its Lead, checked on
 *     every read and write. A member who leaves loses it at once. Staff have
 *     no screen for it: what is shared in the circle stays in the circle (a
 *     concern still goes to the safeguarding desk through "Raise a concern").
 *   · Anyone in the circle can answer a post with one tap ("I can help",
 *     "I'm interested", "Thank you for this"); the author is emailed once per
 *     answer. Nobody answers their own post.
 *   · The author takes a post down; so can the circle's Lead. Nobody else.
 */
declare(strict_types=1);

final class CircleBoard
{
    /** kind => [button, heading, answer, theme reason] */
    public const KINDS = [
        'support'     => ['Ask for support', 'Asking for support', 'I can help', 'Communal resilience'],
        'opportunity' => ['Share an opportunity', 'An opportunity', 'I’m interested', 'Opportunity multiplication'],
        'lesson'      => ['Share a lesson', 'A lesson', 'Thank you for this', 'Collective intelligence'],
    ];
    public const MAX = 600;
    public const SHOW = 30;

    private static bool $ready = false;
    /** Test hook: fn(int $authorId, int $fromId, string $kind) in place of the email. */
    public static ?Closure $notify = null;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $db = Database::pdo();
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS circle_posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            circle_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            kind VARCHAR(16) NOT NULL DEFAULT 'lesson',
            body TEXT,
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            removed_at VARCHAR(32) NOT NULL DEFAULT '',
            removed_by INTEGER NOT NULL DEFAULT 0
        )");
        Database::ensureIndex($db, 'idx_circle_posts_circle', 'circle_posts', 'circle_id');
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS circle_post_answers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        try { Database::execSchema($db, 'CREATE UNIQUE INDEX IF NOT EXISTS ux_circle_post_answer ON circle_post_answers(post_id, user_id)'); } catch (Throwable $e) {}
    }

    /** The circle the member's board belongs to: the one they are an active member of, or the one they lead. 0 if none. */
    public static function circleFor(int $uid, int $asked = 0): int
    {
        if ($uid <= 0) return 0;
        $ids = [];
        $p = Circles::placeOf($uid);
        if ($p && $p['status'] === 'active') $ids[] = (int) $p['circle_id'];
        foreach (Circles::led($uid) as $c) if (($c['status'] ?? 'open') === 'open') $ids[] = (int) $c['id'];
        if ($asked > 0) return in_array($asked, $ids, true) ? $asked : 0;
        return $ids[0] ?? 0;
    }

    private static function inCircle(int $uid, int $circleId): bool { return $circleId > 0 && self::circleFor($uid, $circleId) === $circleId; }

    private static function isLead(int $uid, int $circleId): bool
    {
        $c = Circles::get($circleId);
        return $c !== null && (int) $c['lead_id'] === $uid;
    }

    /**
     * The board as the member may see it, newest first.
     * @return array{ok:bool, error:string, circle_id:int, posts:list<array>}
     */
    public static function list(int $uid, int $circleId = 0): array
    {
        self::ensure();
        $cid = self::circleFor($uid, $circleId);
        if ($cid === 0) return ['ok' => false, 'error' => 'Only members of a circle see its board.', 'circle_id' => 0, 'posts' => []];
        $db = Database::pdo();
        $st = $db->prepare("SELECT p.id, p.user_id, p.kind, p.body, p.created_at, u.name FROM circle_posts p JOIN lms_users u ON u.id = p.user_id
            WHERE p.circle_id = ? AND p.removed_at = '' ORDER BY p.id DESC LIMIT " . self::SHOW);
        $st->execute([$cid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $ans = $db->prepare('SELECT a.user_id, u.name FROM circle_post_answers a JOIN lms_users u ON u.id = a.user_id WHERE a.post_id = ? ORDER BY a.id');
        $lead = self::isLead($uid, $cid);
        $out = [];
        foreach ($rows as $r) {
            $ans->execute([(int) $r['id']]);
            $by = $ans->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $mine = (int) $r['user_id'] === $uid;
            $out[] = ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'heading' => self::KINDS[$r['kind']][1] ?? '', 'answer' => self::KINDS[$r['kind']][2] ?? '',
                      'body' => (string) $r['body'], 'name' => (string) $r['name'], 'mine' => $mine, 'at' => (string) $r['created_at'],
                      'answers' => array_map(static fn($a) => (string) $a['name'], $by),
                      'answered' => in_array($uid, array_map(static fn($a) => (int) $a['user_id'], $by), true),
                      'can_remove' => $mine || $lead];
        }
        return ['ok' => true, 'error' => '', 'circle_id' => $cid, 'posts' => $out];
    }

    /** @return array{ok:bool, error:string, id:int} */
    public static function post(int $uid, int $circleId, string $kind, string $body): array
    {
        self::ensure();
        $cid = self::circleFor($uid, $circleId);
        if ($cid === 0) return ['ok' => false, 'error' => 'Only members of a circle can post on its board.', 'id' => 0];
        if (!isset(self::KINDS[$kind])) return ['ok' => false, 'error' => 'Choose what kind of post it is.', 'id' => 0];
        $body = trim((string) preg_replace('/[ \t]+/u', ' ', str_replace("\r", '', $body)));
        if (mb_strlen($body) < 3) return ['ok' => false, 'error' => 'Write a few words first.', 'id' => 0];
        if (mb_strlen($body) > self::MAX) return ['ok' => false, 'error' => 'Keep it under ' . self::MAX . ' characters.', 'id' => 0];
        $db = Database::pdo();
        $db->prepare('INSERT INTO circle_posts (circle_id, user_id, kind, body, created_at) VALUES (?,?,?,?,?)')->execute([$cid, $uid, $kind, $body, gmdate('Y-m-d H:i:s')]);
        return ['ok' => true, 'error' => '', 'id' => (int) $db->lastInsertId()];
    }

    private static function find(int $postId): ?array
    {
        $st = Database::pdo()->prepare("SELECT * FROM circle_posts WHERE id = ? AND removed_at = ''");
        $st->execute([$postId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** One tap: "I can help", "I'm interested", "Thank you for this". The author is told once. */
    public static function answer(int $uid, int $postId): array
    {
        self::ensure();
        $p = self::find($postId);
        if (!$p || !self::inCircle($uid, (int) $p['circle_id'])) return ['ok' => false, 'error' => 'That post is not on your circle’s board.'];
        if ((int) $p['user_id'] === $uid) return ['ok' => false, 'error' => 'You cannot answer your own post.'];
        $db = Database::pdo();
        $have = $db->prepare('SELECT 1 FROM circle_post_answers WHERE post_id = ? AND user_id = ?'); $have->execute([$postId, $uid]);
        if ($have->fetchColumn()) return ['ok' => true, 'error' => ''];
        $db->prepare('INSERT INTO circle_post_answers (post_id, user_id, created_at) VALUES (?,?,?)')->execute([$postId, $uid, gmdate('Y-m-d H:i:s')]);
        self::tell((int) $p['user_id'], $uid, (string) $p['kind']);
        return ['ok' => true, 'error' => ''];
    }

    /** The author, or the circle's Lead, takes a post down. */
    public static function remove(int $uid, int $postId): array
    {
        self::ensure();
        $p = self::find($postId);
        if (!$p || !self::inCircle($uid, (int) $p['circle_id'])) return ['ok' => false, 'error' => 'That post is not on your circle’s board.'];
        if ((int) $p['user_id'] !== $uid && !self::isLead($uid, (int) $p['circle_id'])) return ['ok' => false, 'error' => 'Only the person who posted it, or the circle’s Lead, can take it down.'];
        Database::pdo()->prepare('UPDATE circle_posts SET removed_at = ?, removed_by = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $uid, $postId]);
        return ['ok' => true, 'error' => ''];
    }

    private static function tell(int $authorId, int $fromId, string $kind): void
    {
        if (self::$notify) { (self::$notify)($authorId, $fromId, $kind); return; }
        if (!class_exists('Mailer')) return;
        try {
            $st = Database::pdo()->prepare('SELECT id, name, email FROM lms_users WHERE id IN (?, ?)'); $st->execute([$authorId, $fromId]);
            $who = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $who[(int) $r['id']] = $r;
            $to = $who[$authorId] ?? null; $from = $who[$fromId] ?? null;
            if (!$to || !$from || trim((string) $to['email']) === '') return;
            $what = ['support' => 'can help with what you asked for', 'opportunity' => 'is interested in the opportunity you shared', 'lesson' => 'thanked you for the lesson you shared'][$kind] ?? 'answered your post';
            $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
            $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
            $html = Mailer::shell('Circle of Influence', ['Hi ' . $h((string) $to['name']) . ',', $h((string) $from['name']) . ' ' . $what . ' on your circle’s board.'],
                ['text' => 'Open the circle board', 'url' => $site . '/portal/#circle-board']);
            Mailer::send((string) $to['email'], (string) $from['name'] . ' answered you in your circle', $html);
        } catch (Throwable $e) { error_log('[circle-board] tell: ' . $e->getMessage()); }
    }
}
