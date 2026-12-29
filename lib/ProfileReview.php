<?php
/**
 * lib/ProfileReview.php — a member edits their own profile, and the AI reads the change
 * before it is saved (ADR 0146).
 *
 *   submit($uid, $email, $in)   the member's edit from "Your profile" (portal/profile-update.php).
 *                               Checked by the same rules as joining (MemberSetup::check), then:
 *                                 - nothing changed: nothing is saved;
 *                                 - only the phone, gender, profession or emergency contact
 *                                   changed: saved at once (fixed lists and numbers, no words to read);
 *                                 - a name, the place or "About you" changed: the AI reads the
 *                                   change. Fine: saved. Not fine (rude, a joke name, an advert,
 *                                   someone else's identity): declined, and the member is told why.
 *                                   A new name that looks like another person: waits for the office.
 *                                   The AI cannot answer: waits, and the cron asks again.
 *   pending($uid)               the member's own change still waiting, for the page to say so.
 *   retryHeld($max)             the cron: ask the AI again about changes it could not answer.
 *   queue($status)              the office's list (admin/api.php profile_reviews).
 *   decide($id, $apply, $actor) the office saves or declines a waiting change. Nobody decides
 *                               their own; audited.
 *
 * Phone numbers, the date of birth and the emergency contact never go to the AI, and the
 * audit names the fields changed, never their values. One change waits per member: a newer
 * edit replaces an older one still waiting.
 */
declare(strict_types=1);

final class ProfileReview
{
    /** What "Your profile" edits. The date of birth is the office's (it carries the birthday gift); the title is in Settings. */
    public const FIELDS = ['first_name', 'last_name', 'gender', 'phone', 'profession', 'location', 'about', 'ec_name', 'ec_relation', 'ec_phone'];
    /** The words the AI reads, when one of them changed. */
    public const READ = ['first_name', 'last_name', 'location', 'about'];

    /** Test hook: fn(array $was, array $now): array{ok:bool, verdict?:string, reason?:string, via?:string}. */
    public static ?Closure $reviewer = null;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        MemberSetup::ensure();
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS profile_reviews (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            email VARCHAR(190) NOT NULL DEFAULT '',
            fields TEXT,
            changed VARCHAR(255) NOT NULL DEFAULT '',
            status VARCHAR(10) NOT NULL DEFAULT 'held',
            waits_for VARCHAR(10) NOT NULL DEFAULT 'ai',
            reason VARCHAR(240) NOT NULL DEFAULT '',
            reviewed_by VARCHAR(160) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            reviewed_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema(Database::pdo(), 'CREATE INDEX IF NOT EXISTS ix_profile_reviews_user ON profile_reviews(user_id, status)');
    }

    /** The member's own edit. $uid and $email come from the session, never the request. */
    public static function submit(int $uid, string $email, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('Please sign in.', 'not_found');
        $was = MemberSetup::state($uid);
        if (!$was['complete']) return self::no('Finish joining first: your profile is set up there.', 'not_ready');
        $now = [];
        foreach (self::FIELDS as $k) $now[$k] = array_key_exists($k, $in) ? trim((string) $in[$k]) : $was[$k];
        $now['dob'] = $was['dob'];
        if (($e = MemberSetup::check($now, $uid)) !== null) return self::no($e);
        $changed = self::changed($was, $now);
        if ($changed === []) return ['ok' => true, 'status' => 'unchanged', 'message' => 'Nothing changed.'];
        /* "About you" is read by other members: a number or an email there is refused before anything else. */
        if (in_array('about', $changed, true) && preg_match('~[\w.+-]+@[\w-]+\.\w|\d[\d\s-]{8,}\d~', $now['about'])) {
            return self::no('Keep phone numbers and email addresses out of "About you": other members read it.');
        }
        $pdo = Database::pdo();
        /* A newer edit replaces one still waiting. */
        $pdo->prepare("UPDATE profile_reviews SET status = 'replaced', reviewed_at = ? WHERE user_id = ? AND status = 'held'")->execute([self::now(), $uid]);
        $pdo->prepare('INSERT INTO profile_reviews (user_id, email, fields, changed, status, waits_for, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$uid, strtolower(trim($email)), json_encode($now), implode(',', $changed), 'held', 'ai', self::now()]);
        $id = (int) $pdo->lastInsertId();
        if (array_intersect($changed, self::READ) === []) {
            $st = self::settle($id, true, 'Only numbers and choices from the lists changed.', 'rules');
        } else {
            $st = self::review($id);
        }
        $row = self::row($id);
        return match ($st) {
            'applied'  => ['ok' => true, 'status' => 'applied', 'message' => 'Saved.'],
            'declined' => ['ok' => false, 'status' => 'declined', 'code' => 'declined', 'error' => 'Not saved: ' . self::sentence((string) ($row['reason'] ?? 'the change did not pass the check.'))],
            default    => ['ok' => true, 'status' => 'held', 'message' => ($row['waits_for'] ?? '') === 'office'
                ? 'Sent to the office: a change of name is checked by a person. Your profile shows the old details until then.'
                : 'Waiting for a check. Your profile shows the old details until it passes; you will get a notification.'],
        };
    }

    /** The member's own change still waiting, or null. */
    public static function pending(int $uid): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM profile_reviews WHERE user_id = ? AND status = 'held' ORDER BY id DESC LIMIT 1");
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => (int) $r['id'], 'changed' => array_values(array_filter(explode(',', (string) $r['changed']))), 'waits_for' => (string) $r['waits_for'], 'at' => (string) $r['created_at']] : null;
    }

    /** The AI's reading of one waiting change. Returns its status after: applied, declined or held. */
    public static function review(int $id): string
    {
        self::ensure();
        $r = self::row($id);
        if (!$r || $r['status'] !== 'held' || $r['waits_for'] !== 'ai') return $r['status'] ?? 'none';
        $now = json_decode((string) $r['fields'], true) ?: [];
        $was = MemberSetup::state((int) $r['user_id']);
        $a = self::$reviewer ? (self::$reviewer)(self::readable($was), self::readable($now)) : self::askAi(self::readable($was), self::readable($now));
        if (empty($a['ok'])) return 'held';
        $reason = mb_substr(trim((string) ($a['reason'] ?? '')), 0, 200);
        $by = 'ai:' . ((string) ($a['via'] ?? '') ?: 'ai');
        return match ((string) ($a['verdict'] ?? '')) {
            'apply'   => self::settle($id, true, $reason, $by),
            'decline' => self::settle($id, false, $reason !== '' ? $reason : 'the change did not pass the check.', $by),
            default   => self::toOffice($id, $reason, $by),
        };
    }

    /** The cron: ask again about changes the AI could not answer. Returns how many were decided. */
    public static function retryHeld(int $max = 20): int
    {
        self::ensure();
        $ids = Database::pdo()->query("SELECT id FROM profile_reviews WHERE status = 'held' AND waits_for = 'ai' ORDER BY id LIMIT " . max(1, min(100, $max)))->fetchAll(PDO::FETCH_COLUMN);
        $n = 0;
        foreach ($ids as $id) if (in_array(self::review((int) $id), ['applied', 'declined'], true)) $n++;
        return $n;
    }

    /** The office's list: held (waiting), applied, declined or all, newest first. Values only for the words the AI reads. */
    public static function queue(string $status = 'held'): array
    {
        self::ensure();
        $where = in_array($status, ['held', 'applied', 'declined'], true) ? 'WHERE r.status = ' . Database::pdo()->quote($status) : "WHERE r.status <> 'replaced'";
        $rows = Database::pdo()->query("SELECT r.*, u.name AS name FROM profile_reviews r LEFT JOIN lms_users u ON u.id = r.user_id $where ORDER BY r.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static function ($r) {
            $now = json_decode((string) $r['fields'], true) ?: [];
            return ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'email' => (string) $r['email'], 'status' => (string) $r['status'], 'waits_for' => (string) $r['waits_for'],
                    'changed' => array_values(array_filter(explode(',', (string) $r['changed']))), 'new' => self::readable($now), 'reason' => (string) $r['reason'],
                    'reviewed_by' => (string) $r['reviewed_by'], 'at' => (string) $r['created_at']];
        }, $rows);
    }

    /** The office saves or declines a waiting change. $actor is the Studio account's email: nobody decides their own. */
    public static function decide(int $id, bool $apply, string $actor, string $note = ''): array
    {
        self::ensure();
        $r = self::row($id);
        if (!$r) return self::no('That change was not found.', 'not_found');
        if ($r['status'] !== 'held') return self::no('That change was already decided.');
        $actor = strtolower(trim($actor));
        if ($actor === '' || ($actor === strtolower((string) $r['email']) && !AdminRoles::alone($actor, 'members', ($apply ? 'Saved' : 'Declined') . ' a change to their own profile', 'profile_change:' . $id))) return self::no('This is your own profile. Somebody else decides it.', 'own');
        $note = mb_substr(trim($note), 0, 200);
        if (!$apply && $note === '') return self::no('Say why, in a few words: the member is shown it.');
        $st = self::settle($id, $apply, $note !== '' ? $note : 'Checked by the office.', $actor);
        return $st === ($apply ? 'applied' : 'declined') ? ['ok' => true, 'status' => $st] : self::no('The change could not be saved: the profile no longer passes the rules.');
    }

    /* ── inside ─────────────────────────────────────────────────────────── */

    /** Save it to the profile, or decline it; once, audited, and the member is told when it was not at once. */
    private static function settle(int $id, bool $apply, string $reason, string $by): string
    {
        $r = self::row($id);
        if (!$r || $r['status'] !== 'held') return $r['status'] ?? 'none';
        $uid = (int) $r['user_id'];
        if ($apply) {
            $s = MemberSetup::save($uid, (string) $r['email'], json_decode((string) $r['fields'], true) ?: []);
            if (empty($s['ok'])) { $apply = false; $reason = (string) ($s['error'] ?? 'the profile no longer passes the rules.'); }
        }
        $status = $apply ? 'applied' : 'declined';
        $up = Database::pdo()->prepare("UPDATE profile_reviews SET status = ?, reason = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ? AND status = 'held'");
        $up->execute([$status, mb_substr($reason, 0, 240), mb_substr($by, 0, 160), self::now(), $id]);
        if ($up->rowCount() !== 1) return 'none';
        AdminAudit::log('people', $apply ? 'profile_review_applied' : 'profile_review_declined', 'user:' . $uid,
            ($apply ? 'Saved a profile change: ' : 'Declined a profile change: ') . str_replace(',', ', ', (string) $r['changed']) . ($apply ? '' : ' (' . $reason . ')'), null, $by);
        /* Decided later (by the cron or the office): a notification. At once: the page says so. */
        if ($by !== 'rules' && strtotime((string) $r['created_at'] . ' UTC') < time() - 5 && class_exists('Notifications')) {
            try {
                Notifications::push($uid, 'profile', $apply ? 'Your profile change is saved' : 'Your profile change was not saved',
                    $apply ? '' : self::sentence($reason), '/portal/#profile', 'profile-review:' . $id);
            } catch (Throwable $e) {}
        }
        return $status;
    }

    private static function toOffice(int $id, string $reason, string $by): string
    {
        Database::pdo()->prepare("UPDATE profile_reviews SET waits_for = 'office', reason = ?, reviewed_by = ? WHERE id = ? AND status = 'held'")
            ->execute([mb_substr($reason !== '' ? $reason : 'The AI asked for a person to check it.', 0, 240), $by, $id]);
        return 'held';
    }

    /** Ask the AI, the bulk route first. @return array{ok:bool, verdict?:string, reason?:string, via?:string} */
    private static function askAi(array $was, array $now): array
    {
        if (!class_exists('AvRouter') || !AvRouter::available(AvRouter::JOB_BULK)) return ['ok' => false];
        $sys = 'You check a change a member of Afrovanguard, a Nigerian youth organisation, made to their own profile. Other members see the name, the place and "About you". '
             . 'Answer "apply" if it reads like a real person describing themselves: real names in any language, a real place, about text that is respectful, even if short, informal or in Pidgin. '
             . 'Answer "decline" if any part insults, mocks, is sexual, hateful or threatening, advertises or asks for money, is a joke or fake name, or claims an office or title in Afrovanguard. '
             . 'Answer "office" if the new name looks like a different person from the old one (not a spelling fix, a married name or an added name), or if you are unsure. '
             . 'JSON only: {"verdict":"apply"|"decline"|"office","reason":"a few plain words for the member"}';
        $prompt = "Before:\n" . self::lines($was) . "\n\nAfter:\n" . self::lines($now);
        $r = AvRouter::complete(AvRouter::JOB_BULK, $prompt, ['system' => $sys, 'max_tokens' => 90, 'temperature' => 0.0, 'actor' => 'profile.review']);
        if (empty($r['ok'])) return ['ok' => false];
        $j = json_decode((string) preg_replace('/^[^{]*|[^}]*$/s', '', (string) $r['text']), true);
        if (!is_array($j) || !in_array($j['verdict'] ?? '', ['apply', 'decline', 'office'], true)) return ['ok' => false];
        return ['ok' => true, 'verdict' => (string) $j['verdict'], 'reason' => (string) ($j['reason'] ?? ''), 'via' => (string) ($r['provider'] ?? '')];
    }

    /** Only the words the AI may read: names, place and about. Never a phone, a birthday or the emergency contact. */
    private static function readable(array $p): array
    {
        $o = [];
        foreach (self::READ as $k) $o[$k] = (string) ($p[$k] ?? '');
        return $o;
    }

    private static function lines(array $p): string
    {
        $n = ['first_name' => 'First name', 'last_name' => 'Last name', 'location' => 'Place', 'about' => 'About you'];
        $out = [];
        foreach ($p as $k => $v) $out[] = ($n[$k] ?? $k) . ': ' . str_replace(["\r", "\n"], ' ', $v);
        return implode("\n", $out);
    }

    private static function changed(array $was, array $now): array
    {
        $norm = static fn(string $k, string $v): string => in_array($k, ['phone', 'ec_phone'], true) ? substr((string) preg_replace('/\D/', '', $v), -10)
            : ($k === 'about' ? Bio::tidy($v) : preg_replace('/\s+/u', ' ', trim($v)));
        $out = [];
        foreach (self::FIELDS as $k) if ($norm($k, (string) ($was[$k] ?? '')) !== $norm($k, (string) ($now[$k] ?? ''))) $out[] = $k;
        return $out;
    }

    private static function row(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM profile_reviews WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function sentence(string $s): string
    {
        $s = trim($s);
        return $s === '' ? '' : rtrim(mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1), '.') . '.';
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function no(string $error, string $code = 'invalid'): array { return ['ok' => false, 'error' => $error, 'code' => $code]; }
}
