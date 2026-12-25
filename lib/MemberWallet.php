<?php
/**
 * lib/MemberWallet.php — the member turns their wallet on (ADR 0125).
 *
 * The 2027 framework asks every member to "activate your wallet" so that
 * eligible community money (birthday and other showers, approved bonuses,
 * project pay) has somewhere to go. The wallet already exists (portal Wallet:
 * MemberStatement, BirthdayGifts, NGG pay); what it lacked was the member
 * saying where their money should be paid and agreeing to how it works.
 *
 * Activating is: the bank account the office pays into, and agreeing to TERMS,
 * which say the framework's safeguards out loud: points are never cash, nothing
 * is promised that is not already funded, and gifts, earnings and dues are
 * kept apart. It moves no money and creates no balance: withdrawals still go
 * through their own two-person routes (BirthdayGifts and the rest), which only
 * read the saved account to fill the form in.
 *
 * Only the member writes their own row. The account number is never put in the
 * audit trail or shown back whole (last four only), and the member may turn the
 * wallet off, which deletes the account details.
 */
declare(strict_types=1);

final class MemberWallet
{
    public const TERMS_VERSION = '2027-01';
    public const TERMS = 'Your wallet holds money the community gives you and money Afrovanguard has approved for you. '
        . 'Impact and Quest points are recognition and are never paid out as cash. '
        . 'A benefit is offered only when the money for it is already there. '
        . 'Gifts, earnings, dues and contributions are kept apart on your statement, and every payout is checked by two people in the office.';

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS member_wallets (
            user_id INTEGER PRIMARY KEY,
            bank VARCHAR(80) NOT NULL DEFAULT '',
            account_no VARCHAR(10) NOT NULL DEFAULT '',
            account_name VARCHAR(120) NOT NULL DEFAULT '',
            terms_version VARCHAR(12) NOT NULL DEFAULT '',
            activated_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
    }

    /** The member's wallet: active only with an account on file and the current terms agreed. */
    public static function of(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM member_wallets WHERE user_id = ?');
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $no = (string) ($r['account_no'] ?? '');
        return [
            'active' => $no !== '' && ($r['terms_version'] ?? '') === self::TERMS_VERSION,
            'bank' => (string) ($r['bank'] ?? ''),
            'account_last4' => $no !== '' ? substr($no, -4) : '',
            'account_name' => (string) ($r['account_name'] ?? ''),
            'activated_at' => (string) ($r['activated_at'] ?? ''),
        ];
    }

    public static function isActive(int $uid): bool
    {
        try { return self::of($uid)['active']; } catch (Throwable $e) { return false; }
    }

    /** The full account, for the member's own withdrawal form only. */
    public static function accountFor(int $uid): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT bank, account_no, account_name FROM member_wallets WHERE user_id = ? AND account_no != ?');
        $st->execute([$uid, '']);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['bank' => (string) $r['bank'], 'account_no' => (string) $r['account_no'], 'account_name' => (string) $r['account_name']] : null;
    }

    /** Turn the wallet on, or change the account. */
    public static function activate(int $uid, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('Please sign in.');
        if (empty($in['agree']) || (string) ($in['terms_version'] ?? '') !== self::TERMS_VERSION) return self::no('Agree to how the wallet works to turn it on.');
        $bank = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['bank'] ?? ''))));
        $name = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['account_name'] ?? ''))));
        $no = (string) preg_replace('/\D/', '', (string) ($in['account_no'] ?? ''));
        if ($bank === '' || mb_strlen($bank) > 80) return self::no('Name your bank.');
        if (strlen($no) !== 10) return self::no('An account number has 10 digits.');
        if ($name === '' || mb_strlen($name) > 120) return self::no('Give the name on the account.');
        if (preg_match('~https?://|www\.~i', $bank . ' ' . $name)) return self::no('Leave links out.');
        $was = self::of($uid);
        $now = gmdate('Y-m-d H:i:s');
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM member_wallets WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('INSERT INTO member_wallets (user_id, bank, account_no, account_name, terms_version, activated_at, updated_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$uid, $bank, $no, $name, self::TERMS_VERSION, $was['activated_at'] !== '' ? $was['activated_at'] : $now, $now]);
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('member', $was['active'] ? 'wallet_account_changed' : 'wallet_activated', 'user:' . $uid, ($was['active'] ? 'Changed the wallet account' : 'Turned the wallet on') . ' (' . $bank . ' ····' . substr($no, -4) . ')', null, self::emailOf($uid)); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'wallet' => self::of($uid)];
    }

    /** Turn the wallet off: the account details are deleted. */
    public static function deactivate(int $uid): array
    {
        self::ensure();
        $was = self::of($uid);
        Database::pdo()->prepare('DELETE FROM member_wallets WHERE user_id = ?')->execute([$uid]);
        if ($was['active'] && class_exists('AdminAudit')) {
            try { AdminAudit::log('member', 'wallet_deactivated', 'user:' . $uid, 'Turned the wallet off', null, self::emailOf($uid)); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'wallet' => self::of($uid)];
    }

    private static function emailOf(int $uid): string
    {
        try { $st = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$uid]); return (string) ($st->fetchColumn() ?: 'member:' . $uid); }
        catch (Throwable $e) { return 'member:' . $uid; }
    }

    private static function no(string $error): array { return ['ok' => false, 'error' => $error]; }
}
