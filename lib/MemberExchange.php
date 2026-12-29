<?php
/**
 * lib/MemberExchange.php — members' needs and offers, matched by skill, and the members'
 * business directory (the 2027 framework's "Needs & Offers" and "Business Directory";
 * ADR 0127).
 *
 * NEEDS AND OFFERS
 *   · A member posts what they need, or what they can offer: a kind, an optional skill
 *     from MemberDetails::SKILLS, a short title and a few lines. At most OPEN_MAX open.
 *   · Staff check every post before other members see it, as Love Stations check every
 *     Love Exchange need (lib/LoveExchangeFeed.php). Declining needs a reason the member
 *     sees. Nobody checks their own post. Every decision is audited.
 *   · No money changes hands here: a post or a reply carrying an account number, a phone
 *     number, an email or a link is refused. Money goes through Finance requests and the
 *     wallet, which two people check.
 *   · Matching: a need with a skill is shown first, marked "Matches your skills", to the
 *     members who list that skill. Once it is shown to members, up to MATCH_NOTIFY of
 *     them get a bell, the poster's centre first. Their skills are never shown to anyone.
 *   · Another member answers with "I can help" and a line. Only the poster reads the
 *     answers, with each helper's first name and centre. One answer each.
 *   · The poster closes their own post when it is met. Posts close themselves after
 *     OPEN_DAYS.
 *
 * THE BUSINESS DIRECTORY
 *   Members who ticked "List it in the members' business directory" on My growth
 *   (MemberDetails, ADR 0125), with a name and a sector. Only signed-in members see it.
 */
declare(strict_types=1);

final class MemberExchange
{
    public const POST_KINDS = ['need' => 'I need', 'offer' => 'I can offer'];
    /** Love Exchange's categories (LoveExchangeFeed::KINDS), plus the ones members trade among themselves. */
    public const CATEGORIES = [
        'skills' => 'Skills and advice', 'work' => 'Work and jobs', 'business' => 'Business support', 'education' => 'Education',
        'health' => 'Health', 'food' => 'Food', 'clothing' => 'Clothing', 'shelter' => 'Shelter', 'livelihood' => 'Livelihood', 'services' => 'Services',
    ];
    public const STATUSES = ['pending' => 'Waiting to be checked', 'open' => 'Shown to members', 'declined' => 'Not shown', 'closed' => 'Closed'];
    public const TITLE = [6, 100];
    public const BODY_MAX = 500;
    public const REPLY_MAX = 300;
    public const REASON_MAX = 300;
    public const OPEN_MAX = 3;
    public const OPEN_DAYS = 60;
    public const MATCH_NOTIFY = 10;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $db = Database::pdo();
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS member_exchange_posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            kind VARCHAR(8) NOT NULL DEFAULT '',
            category VARCHAR(16) NOT NULL DEFAULT '',
            skill VARCHAR(32) NOT NULL DEFAULT '',
            title VARCHAR(100) NOT NULL DEFAULT '',
            body VARCHAR(500) NOT NULL DEFAULT '',
            status VARCHAR(10) NOT NULL DEFAULT 'pending',
            reason VARCHAR(300) NOT NULL DEFAULT '',
            decided_by VARCHAR(191) NOT NULL DEFAULT '',
            decided_at VARCHAR(32) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            closed_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($db, 'ix_member_exchange_posts_status', 'member_exchange_posts', 'status, kind');
        Database::ensureIndex($db, 'ix_member_exchange_posts_user', 'member_exchange_posts', 'user_id');
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS member_exchange_replies (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER NOT NULL DEFAULT 0,
            user_id INTEGER NOT NULL DEFAULT 0,
            body VARCHAR(300) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($db, 'ux_member_exchange_replies', 'member_exchange_replies', 'post_id, user_id', true);
    }

    /* ══ The member's own posts ═════════════════════════════════════════ */

    public static function post(int $uid, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('Please sign in.');
        $kind = (string) ($in['kind'] ?? '');
        if (!isset(self::POST_KINDS[$kind])) return self::no('Say whether you need something or can offer it.');
        $cat = (string) ($in['category'] ?? '');
        if (!isset(self::CATEGORIES[$cat])) return self::no('Choose what it is about.');
        $skill = (string) ($in['skill'] ?? '');
        if ($skill !== '' && !isset(MemberDetails::SKILLS[$skill])) return self::no('Choose a skill from the list, or none.');
        $title = self::flat((string) ($in['title'] ?? ''));
        $body = trim((string) preg_replace("/[ \t]+/u", ' ', strip_tags((string) ($in['body'] ?? ''))));
        if (mb_strlen($title) < self::TITLE[0]) return self::no('Give it a title of at least ' . self::TITLE[0] . ' characters.');
        if (mb_strlen($title) > self::TITLE[1]) return self::no('Keep the title to ' . self::TITLE[1] . ' characters.');
        if (mb_strlen($body) > self::BODY_MAX) return self::no('Keep it to ' . self::BODY_MAX . ' characters.');
        if (($why = self::contactIn($title . ' ' . $body)) !== null) return self::no($why);
        self::expire();
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM member_exchange_posts WHERE user_id = ? AND status IN ('pending','open')");
        $st->execute([$uid]);
        if ((int) $st->fetchColumn() >= self::OPEN_MAX) return self::no('You have ' . self::OPEN_MAX . ' posts open. Close one first.', 'limit');
        Database::pdo()->prepare("INSERT INTO member_exchange_posts (user_id, kind, category, skill, title, body, status, created_at) VALUES (?,?,?,?,?,?,'pending',?)")
            ->execute([$uid, $kind, $cat, $skill, $title, $body, self::now()]);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    /** The poster closes their own post (met, or no longer needed). */
    public static function close(int $uid, int $id): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("UPDATE member_exchange_posts SET status = 'closed', closed_at = ? WHERE id = ? AND user_id = ? AND status IN ('pending','open')");
        $st->execute([self::now(), $id, $uid]);
        return $st->rowCount() === 1 ? ['ok' => true] : self::no('No such open post.', 'not_found');
    }

    /** The member's own posts, newest first, each with its answers (only the poster reads them). */
    public static function mine(int $uid): array
    {
        self::ensure();
        self::expire();
        $st = Database::pdo()->prepare('SELECT * FROM member_exchange_posts WHERE user_id = ? ORDER BY id DESC LIMIT 20');
        $st->execute([$uid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
            $r = Database::pdo()->prepare('SELECT r.body, r.created_at, u.name, mp.centre FROM member_exchange_replies r JOIN lms_users u ON u.id = r.user_id
                LEFT JOIN member_profiles mp ON mp.user_id = r.user_id WHERE r.post_id = ? ORDER BY r.id');
            $r->execute([(int) $p['id']]);
            $out[] = self::shape($p) + ['reason' => (string) $p['reason'], 'replies' => array_map(static fn($x) => ['from' => self::first((string) $x['name']),
                'centre' => (string) ($x['centre'] ?? ''), 'body' => (string) $x['body'], 'at' => (string) $x['created_at']], $r->fetchAll(PDO::FETCH_ASSOC) ?: [])];
        }
        return $out;
    }

    /* ══ What other members see ═════════════════════════════════════════ */

    /**
     * Open posts by other members, matches to the viewer's skills first, then newest.
     * Each says only the poster's first name and centre, and whether the viewer answered.
     */
    public static function board(int $viewer, string $kind = '', int $limit = 40): array
    {
        self::ensure();
        self::expire();
        $mySkills = self::skillsOf($viewer);
        $sql = "SELECT p.*, u.name, mp.centre FROM member_exchange_posts p JOIN lms_users u ON u.id = p.user_id LEFT JOIN member_profiles mp ON mp.user_id = p.user_id
                WHERE p.status = 'open' AND p.user_id <> ?" . (isset(self::POST_KINDS[$kind]) ? ' AND p.kind = ' . Database::pdo()->quote($kind) : '') . ' ORDER BY p.id DESC LIMIT 200';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$viewer]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
            $out[] = self::shape($p) + ['from' => self::first((string) $p['name']), 'centre' => (string) ($p['centre'] ?? ''),
                'match' => $p['kind'] === 'need' && $p['skill'] !== '' && in_array($p['skill'], $mySkills, true), 'answered' => self::answered((int) $p['id'], $viewer)];
        }
        usort($out, static fn($a, $b) => [$b['match'], $b['id']] <=> [$a['match'], $a['id']]);
        return array_slice($out, 0, max(1, min(100, $limit)));
    }

    /** "I can help": one answer per member per post, to an open post that is not their own. */
    public static function reply(int $uid, int $postId, string $body): array
    {
        self::ensure();
        $p = self::row($postId);
        if ($uid <= 0 || !$p || $p['status'] !== 'open') return self::no('That post is no longer open.', 'not_found');
        if ((int) $p['user_id'] === $uid) return self::no('This is your own post.', 'own');
        $body = self::flat($body, self::REPLY_MAX + 1);
        if (mb_strlen($body) < 2) return self::no('Write a line about how you can help.');
        if (mb_strlen($body) > self::REPLY_MAX) return self::no('Keep it to ' . self::REPLY_MAX . ' characters.');
        if (($why = self::contactIn($body)) !== null) return self::no($why);
        if (self::answered($postId, $uid)) return self::no('You have already answered this post.', 'duplicate');
        try {
            Database::pdo()->prepare('INSERT INTO member_exchange_replies (post_id, user_id, body, created_at) VALUES (?,?,?,?)')->execute([$postId, $uid, $body, self::now()]);
        } catch (Throwable $e) { return self::no('You have already answered this post.', 'duplicate'); }
        self::bell((int) $p['user_id'], 'exchange:reply:' . $postId . ':' . $uid, self::nameOf($uid) . ($p['kind'] === 'need' ? ' can help with: ' : ' would like: ') . $p['title'], $body);
        return ['ok' => true];
    }

    /* ══ Staff: check before members see a post ═════════════════════════ */

    public static function queue(): array
    {
        self::ensure();
        $rows = Database::pdo()->query("SELECT p.*, u.name, u.email FROM member_exchange_posts p LEFT JOIN lms_users u ON u.id = p.user_id WHERE p.status = 'pending' ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static fn($p) => self::shape($p) + ['member' => ['id' => (int) $p['user_id'], 'name' => (string) ($p['name'] ?? ''), 'email' => (string) ($p['email'] ?? '')]], $rows);
    }

    /**
     * Show a post to members, or decline it with a reason the member sees. Never one's own
     * ($actorUid is the signed-in staff member's account). Audited. Shown needs with a skill
     * bring a bell to up to MATCH_NOTIFY members who list it, the poster's centre first.
     */
    public static function decide(int $id, bool $show, string $reason, string $actor, int $actorUid): array
    {
        self::ensure();
        $p = self::row($id);
        if (!$p) return self::no('That post is no longer there.', 'not_found');
        if ($p['status'] !== 'pending') return self::no('Someone has already decided this.', 'decided');
        if ($actorUid > 0 && (int) $p['user_id'] === $actorUid && !AdminRoles::alone($actorUid, 'members', ($show ? 'Showed' : 'Declined') . ' their own exchange post', 'exchange:' . $id)) return self::no('This is your own post. Another member of staff decides it.', 'own_record');
        $reason = self::flat($reason, self::REASON_MAX);
        if (!$show && mb_strlen($reason) < 5) return self::no('Say why, so the member knows what to change.');
        $status = $show ? 'open' : 'declined';
        $up = Database::pdo()->prepare("UPDATE member_exchange_posts SET status = ?, reason = ?, decided_by = ?, decided_at = ? WHERE id = ? AND status = 'pending'");
        $up->execute([$status, $reason, mb_substr($actor, 0, 191), self::now(), $id]);
        if ($up->rowCount() !== 1) return self::no('Someone has already decided this.', 'decided');
        AdminAudit::log('people', 'exchange_' . ($show ? 'shown' : 'declined'), 'member:' . (int) $p['user_id'],
            ($show ? 'Showed' : 'Declined') . ' the ' . $p['kind'] . ' "' . $p['title'] . '"' . ($reason !== '' ? ': ' . $reason : ''), null, $actor,
            AdminAudit::changes(['status' => 'pending'], ['status' => $status]));
        self::bell((int) $p['user_id'], 'exchange:decided:' . $id, $show ? 'Your post is shown to members: ' . $p['title'] : 'Your post was not shown: ' . $p['title'], $reason);
        $told = 0;
        if ($show && $p['kind'] === 'need' && $p['skill'] !== '') {
            foreach (self::matchesFor((int) $p['user_id'], (string) $p['skill']) as $m) {
                self::bell($m, 'exchange:match:' . $id, 'A member needs your ' . (MemberDetails::SKILLS[$p['skill']] ?? 'skills'), $p['title'], '/portal/#exchange');
                $told++;
            }
        }
        return ['ok' => true, 'status' => $status, 'matched' => $told];
    }

    /** Up to MATCH_NOTIFY active members who list $skill, not the poster, the poster's centre first. */
    public static function matchesFor(int $poster, string $skill): array
    {
        if (!isset(MemberDetails::SKILLS[$skill])) return [];
        MemberDetails::ensure();
        $st = Database::pdo()->prepare("SELECT t.user_id FROM member_tags t JOIN lms_users u ON u.id = t.user_id AND u.status = 'active'
            LEFT JOIN member_profiles mp ON mp.user_id = t.user_id LEFT JOIN member_profiles me ON me.user_id = ?
            WHERE t.kind = 'skill' AND t.tag = ? AND t.user_id <> ?
            ORDER BY CASE WHEN mp.centre <> '' AND mp.centre = me.centre THEN 0 ELSE 1 END, t.user_id LIMIT " . self::MATCH_NOTIFY);
        $st->execute([$poster, $skill, $poster]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /* ══ The business directory ═════════════════════════════════════════ */

    /** Listed businesses of active members, by sector or a word, A–Z. */
    public static function businesses(string $sector = '', string $q = ''): array
    {
        MemberDetails::ensure();
        $args = [];
        $sql = "SELECT d.business_name, d.business_sector, d.business_about, u.name, mp.centre FROM member_details d JOIN lms_users u ON u.id = d.user_id AND u.status = 'active'
                LEFT JOIN member_profiles mp ON mp.user_id = d.user_id WHERE d.business_listed = 1 AND d.business_name <> '' AND d.business_sector <> ''";
        if (isset(MemberDetails::SECTORS[$sector])) { $sql .= ' AND d.business_sector = ?'; $args[] = $sector; }
        $q = trim(mb_substr($q, 0, 60));
        if ($q !== '') { $sql .= ' AND (LOWER(d.business_name) LIKE ? OR LOWER(d.business_about) LIKE ?)'; $like = '%' . mb_strtolower($q) . '%'; $args[] = $like; $args[] = $like; }
        $st = Database::pdo()->prepare($sql . ' ORDER BY d.business_name LIMIT 300');
        $st->execute($args);
        return array_map(static fn($r) => ['name' => (string) $r['business_name'], 'sector' => (string) $r['business_sector'],
            'sector_label' => MemberDetails::SECTORS[$r['business_sector']] ?? '', 'about' => (string) $r['business_about'],
            'owner' => self::first((string) $r['name']), 'centre' => (string) ($r['centre'] ?? '')], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /* ══ Helpers ════════════════════════════════════════════════════════ */

    /** Close posts open longer than OPEN_DAYS. */
    public static function expire(): void
    {
        Database::pdo()->prepare("UPDATE member_exchange_posts SET status = 'closed', closed_at = ? WHERE status IN ('pending','open') AND created_at < ?")
            ->execute([self::now(), gmdate('Y-m-d H:i:s', time() - self::OPEN_DAYS * 86400)]);
    }

    /** Why a text cannot go up, or null: no links, emails, phone or account numbers. */
    private static function contactIn(string $t): ?string
    {
        if (preg_match('~https?://|www\.|\.(com|ng|net|org)\b~i', $t)) return 'Leave links out. Members reach each other through the answers here.';
        if (str_contains($t, '@')) return 'Leave email addresses out. Members reach each other through the answers here.';
        if (preg_match('~\d[\d\s-]{8,}\d~', $t)) return 'Leave phone and account numbers out. No money changes hands here: use Finance requests for that.';
        return null;
    }

    private static function skillsOf(int $uid): array
    {
        try { return MemberDetails::of($uid)['skills'] ?? []; } catch (Throwable $e) { return []; }
    }

    private static function answered(int $postId, int $uid): bool
    {
        $st = Database::pdo()->prepare('SELECT 1 FROM member_exchange_replies WHERE post_id = ? AND user_id = ?');
        $st->execute([$postId, $uid]);
        return (bool) $st->fetchColumn();
    }

    private static function row(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM member_exchange_posts WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function shape(array $p): array
    {
        return ['id' => (int) $p['id'], 'kind' => (string) $p['kind'], 'kind_label' => self::POST_KINDS[$p['kind']] ?? '', 'category' => (string) $p['category'],
                'category_label' => self::CATEGORIES[$p['category']] ?? '', 'skill' => (string) $p['skill'], 'skill_label' => MemberDetails::SKILLS[$p['skill']] ?? '',
                'title' => (string) $p['title'], 'body' => (string) $p['body'], 'status' => (string) $p['status'], 'status_label' => self::STATUSES[$p['status']] ?? '',
                'created_at' => (string) $p['created_at']];
    }

    private static function flat(string $s, int $max = self::TITLE[1] + 1): string { return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($s))), 0, $max); }
    private static function first(string $name): string { return trim((string) strtok(trim($name), ' ')) ?: 'A member'; }
    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    private static function nameOf(int $uid): string
    {
        try { $st = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?'); $st->execute([$uid]); return self::first((string) $st->fetchColumn()); }
        catch (Throwable $e) { return 'A member'; }
    }

    private static function bell(int $uid, string $key, string $title, string $body = '', string $url = '/portal/#exchange'): void
    {
        if (!class_exists('Notifications')) return;
        try { Notifications::push($uid, 'exchange', $title, $body, $url, $key); } catch (Throwable $e) {}
    }

    private static function no(string $error, string $code = 'invalid'): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
