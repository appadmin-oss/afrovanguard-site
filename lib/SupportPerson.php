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
 *   • The person is told once that they were named, and how it ends.
 *   • A child's parent or guardian is told regardless (lib/Guardians.php);
 *     this is separate and opt-in.
 */
declare(strict_types=1);

final class SupportPerson
{
    public const NAME_MIN = 2;

    public static function ensure(): void
    {
        static $done = false; if ($done) return; $done = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS av_support_persons (
            member_id  INTEGER NOT NULL PRIMARY KEY,
            name       VARCHAR(120) NOT NULL DEFAULT '',
            email      VARCHAR(191) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
    }

    /** @return array{name:string, email:string, since:string}|null */
    public static function of(int $memberId): ?array
    {
        if ($memberId <= 0) return null;
        self::ensure();
        $st = Database::pdo()->prepare('SELECT name, email, created_at FROM av_support_persons WHERE member_id = ?');
        $st->execute([$memberId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['name' => (string) $r['name'], 'email' => (string) $r['email'], 'since' => (string) $r['created_at']] : null;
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
        $pdo->prepare('DELETE FROM av_support_persons WHERE member_id = ?')->execute([$memberId]);
        $pdo->prepare('INSERT INTO av_support_persons (member_id, name, email, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$memberId, $name, $email, gmdate('Y-m-d H:i:s')]);
        self::audit($memberId, 'support.named', $name . ' <' . $email . '>');
        if (!$was || $was['email'] !== $email) {
            $who = (string) $me['name'];
            self::mail($email, $who . ' has named you as their support person', [
                'Hello ' . self::esc($name) . ',',
                self::esc($who) . ' has named you as their support person at Afrovanguard.',
                'From now on you will get a copy of any notice about their fines, damage records, conduct cases or sanctions, so you can help them read it and answer it. You cannot answer for them; they decide.',
                'Only they can remove you, from their portal. If you did not expect this, tell them.',
            ]);
        }
        return ['ok' => true];
    }

    public static function clear(int $memberId): array
    {
        self::ensure();
        if (!self::of($memberId)) return ['ok' => true];
        Database::pdo()->prepare('DELETE FROM av_support_persons WHERE member_id = ?')->execute([$memberId]);
        self::audit($memberId, 'support.removed', '');
        return ['ok' => true];
    }

    /** Copy a notice to the member's support person, if they named one. Returns 1 when one was sent. */
    public static function copy(int $memberId, string $subject, string $html): int
    {
        $p = self::of($memberId);
        if (!$p || !class_exists('Mailer')) return 0;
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
}
