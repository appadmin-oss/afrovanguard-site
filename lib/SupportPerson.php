<?php
/**
 * SupportPerson — somebody a member chooses to be told alongside them.
 *
 * Most NGV and Afrovanguard members are adults, and nobody is copied on an
 * adult's affairs on their behalf. But facing a fine, a deduction or a
 * sanction alone is harder than facing it with somebody: a friend, a mentor,
 * a spouse. So the MEMBER may name one person. From then on that person gets
 * a copy of every notice about the member's fines, damage records, conduct
 * cases and sanctions, so they can help the member read it and answer it.
 *
 *   • Only the member names them, and only the member removes them. Staff
 *     cannot add one; a support person cannot answer, accept or appeal for
 *     the member. They are told, nothing more.
 *   • Nothing is copied until the person agrees, by a button on the page the
 *     invitation links to (/support-person.php). An address typed wrong, or
 *     somebody who never asked, gets one invitation and nothing more.
 *   • At most INVITES_PER_DAY invitations a day, so the form cannot be used
 *     to send mail to strangers. The subject line is fixed, never the
 *     member's own words.
 *   • A copy says what the notice is and where to read it; it never carries
 *     the evidence, which can name other people.
 *   • The person is told when they are named, and when it ends.
 *   • A child's parent or guardian is told regardless (lib/Guardians.php);
 *     this is separate and opt-in.
 */
declare(strict_types=1);

final class SupportPerson
{
    public const NAME_MIN = 2;
    public const INVITES_PER_DAY = 3;
    public const LINK_DAYS = 14;

    public static function ensure(): void
    {
        static $done = false; if ($done) return; $done = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS av_support_persons (
            member_id  INTEGER NOT NULL PRIMARY KEY,
            name       VARCHAR(120) NOT NULL DEFAULT '',
            email      VARCHAR(191) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        $db = Database::pdo();
        foreach (['token_hash' => "VARCHAR(64) NOT NULL DEFAULT ''", 'confirmed_at' => "VARCHAR(32) NOT NULL DEFAULT ''"] as $col => $decl) {
            try { if (!Database::columnExists('av_support_persons', $col)) $db->exec('ALTER TABLE av_support_persons ADD COLUMN ' . $col . ' ' . $decl); }
            catch (Throwable $e) { if (!Database::isBenignSchemaError($e)) throw $e; }
        }
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS av_support_invites (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id INTEGER NOT NULL,
            sent_at   VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($db, 'idx_support_inv', 'av_support_invites', 'member_id, sent_at');
    }

    /** @return array{name:string, email:string, since:string, confirmed:bool}|null */
    public static function of(int $memberId): ?array
    {
        if ($memberId <= 0) return null;
        self::ensure();
        $st = Database::pdo()->prepare('SELECT name, email, created_at, confirmed_at FROM av_support_persons WHERE member_id = ?');
        $st->execute([$memberId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['name' => (string) $r['name'], 'email' => (string) $r['email'], 'since' => (string) $r['created_at'], 'confirmed' => (string) $r['confirmed_at'] !== ''] : null;
    }

    /** The member names (or replaces) their support person. Only ever called for the signed-in member themselves. */
    public static function set(int $memberId, string $name, string $email): array
    {
        self::ensure();
        $name = mb_substr(trim($name), 0, 120);
        $email = mb_strtolower(trim($email));
        if ($memberId <= 0) return ['ok' => false, 'error' => 'Sign in first.'];
        if (mb_strlen($name) < self::NAME_MIN) return ['ok' => false, 'error' => 'Give their name.'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 191) return ['ok' => false, 'error' => 'Give an email address that works.'];
        $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?');
        $st->execute([$memberId]);
        $me = $st->fetch(PDO::FETCH_ASSOC);
        if (!$me) return ['ok' => false, 'error' => 'No such account.'];
        if ($email === mb_strtolower(trim((string) $me['email']))) return ['ok' => false, 'error' => 'That is your own address. Name somebody else.'];
        $was = self::of($memberId);
        $pdo = Database::pdo();
        if ($was && $was['email'] === $email) {
            /* Same person: only the name they are greeted by changes. No new invitation. */
            $pdo->prepare('UPDATE av_support_persons SET name = ? WHERE member_id = ?')->execute([$name, $memberId]);
            return ['ok' => true, 'confirmed' => $was['confirmed']];
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM av_support_invites WHERE member_id = ? AND sent_at >= ?');
        $st->execute([$memberId, gmdate('Y-m-d H:i:s', time() - 86400)]);
        if ((int) $st->fetchColumn() >= self::INVITES_PER_DAY) return ['ok' => false, 'error' => 'You have named somebody ' . self::INVITES_PER_DAY . ' times today. Try again tomorrow.'];
        if ($was) self::ended($was, (string) $me['name']);
        $token = bin2hex(random_bytes(20));
        $pdo->prepare('DELETE FROM av_support_persons WHERE member_id = ?')->execute([$memberId]);
        $pdo->prepare('INSERT INTO av_support_persons (member_id, name, email, created_at, token_hash, confirmed_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$memberId, $name, $email, gmdate('Y-m-d H:i:s'), hash('sha256', $token), '']);
        $pdo->prepare('INSERT INTO av_support_invites (member_id, sent_at) VALUES (?, ?)')->execute([$memberId, gmdate('Y-m-d H:i:s')]);
        self::audit($memberId, 'support.named', 'invited');
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $link = $site . '/support-person.php?m=' . $memberId . '&t=' . $token;
        self::mail($email, 'You have been asked to be a support person at Afrovanguard', [
            'Hello ' . self::esc($name) . ',',
            self::esc((string) $me['name']) . ' has asked you to be their support person at Afrovanguard.',
            'If you agree, you will get a copy of any notice about their fines, damage records, conduct cases or sanctions, so you can help them read it and answer it. You cannot answer for them; they decide.',
            '<a href="' . self::esc($link) . '">Read more and agree</a> (the link works for ' . self::LINK_DAYS . ' days).',
            'If you do not know them or did not expect this, ignore this email. Nothing more will be sent to you.',
        ]);
        return ['ok' => true, 'confirmed' => false];
    }

    /** What the invitation link shows: who asked, if the link is good. */
    public static function invitation(int $memberId, string $token): ?array
    {
        if ($memberId <= 0 || !preg_match('/^[a-f0-9]{40}$/', $token)) return null;
        self::ensure();
        $st = Database::pdo()->prepare('SELECT p.name, p.email, p.created_at, p.token_hash, u.name AS member_name FROM av_support_persons p JOIN lms_users u ON u.id = p.member_id WHERE p.member_id = ?');
        $st->execute([$memberId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || (string) $r['token_hash'] === '' || !hash_equals((string) $r['token_hash'], hash('sha256', $token))) return null;
        if (strtotime((string) $r['created_at'] . ' UTC') < time() - self::LINK_DAYS * 86400) return null;
        return ['name' => (string) $r['name'], 'member_name' => (string) $r['member_name']];
    }

    /** The person agrees, by the button on the invitation page. Single use. */
    public static function confirm(int $memberId, string $token): array
    {
        $inv = self::invitation($memberId, $token);
        if (!$inv) return ['ok' => false, 'error' => 'This link has been used, has expired, or is not right. Ask them to name you again.'];
        $st = Database::pdo()->prepare("UPDATE av_support_persons SET confirmed_at = ?, token_hash = '' WHERE member_id = ? AND token_hash = ?");
        $st->execute([gmdate('Y-m-d H:i:s'), $memberId, hash('sha256', $token)]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This link has been used already.'];
        self::audit($memberId, 'support.agreed', '');
        if (class_exists('Notifications')) {
            try { Notifications::push($memberId, 'info', self::cut($inv['name']) . ' agreed to be your support person', 'They will get a copy of your notices from now on. You can remove them from your portal at any time.', '/portal/#bills', 'support-agreed:' . $memberId); }
            catch (Throwable $e) { /* best effort */ }
        }
        return ['ok' => true, 'member_name' => $inv['member_name']];
    }

    public static function clear(int $memberId): array
    {
        self::ensure();
        $was = self::of($memberId);
        if (!$was) return ['ok' => true];
        Database::pdo()->prepare('DELETE FROM av_support_persons WHERE member_id = ?')->execute([$memberId]);
        $st = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?');
        $st->execute([$memberId]);
        self::ended($was, (string) ($st->fetchColumn() ?: ''));
        self::audit($memberId, 'support.removed', '');
        return ['ok' => true];
    }

    /** Somebody who agreed is told when it ends, so they do not wonder why the copies stopped. */
    private static function ended(array $was, string $memberName): void
    {
        if (!$was['confirmed']) return;
        self::mail($was['email'], 'You are no longer a support person at Afrovanguard', [
            'Hello ' . self::esc($was['name']) . ',',
            self::esc($memberName) . ' has stopped copying their notices to you. You will not get any more.',
        ]);
    }

    /** Copy a notice to the member's support person, if they named one. Returns 1 when one was sent. */
    public static function copy(int $memberId, string $subject, string $html): int
    {
        $p = self::of($memberId);
        if (!$p || !$p['confirmed'] || !class_exists('Mailer')) return 0;
        try {
            return @Mailer::send($p['email'], $subject . ' (a copy for you as support person)',
                '<p>You are receiving this because the member it is about named you as their support person. Only they can answer it; they can remove you from their portal.</p>' . $html) ? 1 : 0;
        } catch (Throwable $e) {
            error_log('[support] mail: ' . $e->getMessage());
            return 0;
        }
    }

    private static function mail(string $to, string $subject, array $rows): void
    {
        if (!class_exists('Mailer')) return;
        try { @Mailer::send($to, $subject, '<p>' . implode('</p><p>', $rows) . '</p>'); }
        catch (Throwable $e) { error_log('[support] mail: ' . $e->getMessage()); }
    }

    private static function audit(int $memberId, string $action, string $detail): void
    {
        if (!class_exists('AdminAudit')) return;
        try { AdminAudit::log('members', $action, 'member#' . $memberId, $detail, null, 'user#' . $memberId); } catch (Throwable $e) { /* best effort */ }
    }

    private static function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
    private static function cut(string $s): string { return mb_substr(preg_replace('/\s+/', ' ', $s) ?? '', 0, 60); }
}
