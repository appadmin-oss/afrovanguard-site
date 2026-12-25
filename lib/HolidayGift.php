<?php
/**
 * lib/HolidayGift.php — every member claims a holiday gift on their portal (owner, 2026-12-24; ADR 0124).
 *
 * The first campaign is Christmas: from OPENS to CLOSES (Lagos days, both included) every
 * member may claim one gift. Claiming gives them, at once, the season's card (their name and
 * photo, to download and share) and a badge on their portal; and a physical gift, which they
 * collect at their centre or have delivered.
 *
 * WHO CLAIMS
 *   A member account, signed in, with a complete profile (MemberSetup::complete: the
 *   profile and the essentials). The portal shows only the setup step until then, so the
 *   gift is the reason to finish it. The id always comes from the session.
 *   One claim per member per season. While it is only claimed, the member may change how
 *   they get it; once the office has packed it, they ask the office.
 *
 * THE PHYSICAL GIFT
 *   claimed  → ready (packed: at the centre, or out for delivery) → handed (received)
 *   or cancelled, with a reason. Staff move it; nobody moves their own (the member's email
 *   is the staff member's). Every step is in the audit log. The address and phone are the
 *   office's to deliver with, shown only to admins, and never in the audit log.
 *
 * WHAT IS TRACKED (the owner: "the sign in and profile completion ought to be tracked")
 *   report(): for every active member account, whether they signed in during the window
 *   (member_visits, the first day), whether their profile is complete and when it was
 *   finished (the later of member_profiles.setup_at and the first saving of the essentials,
 *   from the audit log), whether they claimed, and where the gift is.
 *   Totals, by centre, and a CSV for the people packing and delivering.
 */
declare(strict_types=1);

final class HolidayGift
{
    public const SEASON = 'holidays-2026';
    public const LABEL = 'Holidays 2026';
    public const OPENS = '2026-12-25';
    public const CLOSES = '2027-01-06';
    public const HEADLINE = 'SEASON’S GREETINGS';
    public const CARD_LINE = 'Thank you for every step you took with us this year. Carry the love of this season into 2027, and let us rise bold together.';
    public const STATUSES = ['claimed', 'ready', 'handed', 'cancelled'];
    public const ADDRESS_MIN = 10;
    public const ADDRESS_MAX = 240;
    public const NOTE_MAX = 200;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS holiday_gift_claims (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            season VARCHAR(32) NOT NULL,
            user_id INTEGER NOT NULL,
            how VARCHAR(10) NOT NULL DEFAULT 'pickup',
            centre VARCHAR(60) NOT NULL DEFAULT '',
            address VARCHAR(240) NOT NULL DEFAULT '',
            city VARCHAR(80) NOT NULL DEFAULT '',
            state VARCHAR(40) NOT NULL DEFAULT '',
            phone VARCHAR(32) NOT NULL DEFAULT '',
            note VARCHAR(200) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'claimed',
            claimed_at VARCHAR(32) NOT NULL DEFAULT '',
            changed_at VARCHAR(32) NOT NULL DEFAULT '',
            ready_by VARCHAR(160) NOT NULL DEFAULT '',
            ready_at VARCHAR(32) NOT NULL DEFAULT '',
            handed_by VARCHAR(160) NOT NULL DEFAULT '',
            handed_at VARCHAR(32) NOT NULL DEFAULT '',
            staff_note VARCHAR(200) NOT NULL DEFAULT '',
            UNIQUE (season, user_id)
        )");
    }

    private static function today(): string { return class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'); }
    private static function now(): string { return class_exists('Engage') ? Engage::stamp() : gmdate('Y-m-d H:i:s'); }

    /** The window, Lagos days, both included. The office may move it (AV_HOLIDAY_OPENS / AV_HOLIDAY_CLOSES, YYYY-MM-DD). */
    public static function window(): array
    {
        $o = (string) (Config::get('AV_HOLIDAY_OPENS') ?? ''); $c = (string) (Config::get('AV_HOLIDAY_CLOSES') ?? '');
        $re = '/^\d{4}-\d{2}-\d{2}$/';
        return [preg_match($re, $o) ? $o : self::OPENS, preg_match($re, $c) ? $c : self::CLOSES];
    }

    public static function isOpen(?string $day = null): bool
    {
        [$o, $c] = self::window(); $d = $day ?? self::today();
        return $d >= $o && $d <= $c;
    }

    /** The member's centre, from their profile ('' when they have none). */
    public static function centreOf(int $uid): string
    {
        try {
            $st = Database::pdo()->prepare('SELECT centre FROM member_profiles WHERE user_id = ?'); $st->execute([$uid]);
            return trim((string) ($st->fetchColumn() ?: ''));
        } catch (Throwable $e) { return ''; }
    }

    public static function mine(int $uid): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM holiday_gift_claims WHERE season = ? AND user_id = ?');
        $st->execute([self::SEASON, $uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shape($r) : null;
    }

    private static function shape(array $r): array
    {
        $r['id'] = (int) $r['id']; $r['user_id'] = (int) $r['user_id'];
        return $r;
    }

    /** Claim, or change how to get it while it is only claimed. $uid comes from the session. */
    public static function claim(int $uid, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return ['ok' => false, 'code' => 'signin', 'error' => 'Please sign in.'];
        [$o, $c] = self::window(); $today = self::today();
        if ($today < $o) return ['ok' => false, 'code' => 'closed', 'error' => 'Claims open on ' . self::day($o) . '.'];
        if ($today > $c) return ['ok' => false, 'code' => 'closed', 'error' => 'Claims closed on ' . self::day($c) . '.'];
        if (!MemberSetup::complete($uid)) return ['ok' => false, 'code' => 'profile', 'error' => 'Finish your profile first. Your gift is waiting for you.'];
        $was = self::mine($uid);
        if ($was && $was['status'] !== 'claimed') return ['ok' => false, 'code' => 'locked', 'error' => 'Your gift is already ' . ($was['status'] === 'cancelled' ? 'cancelled' : 'packed') . '. To change anything, ask the office.'];

        $how = (string) ($in['how'] ?? '');
        $v = ['how' => $how, 'centre' => '', 'address' => '', 'city' => '', 'state' => '', 'phone' => '', 'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, self::NOTE_MAX)];
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($phone === '') $phone = (string) (MemberSetup::state($uid)['phone'] ?? '');
        if (!MemberSetup::phoneOk($phone)) return ['ok' => false, 'code' => 'invalid', 'error' => 'Give a phone number we can call when your gift is ready.'];
        $v['phone'] = mb_substr($phone, 0, 32);
        if ($how === 'pickup') {
            $v['centre'] = self::centreOf($uid);
            if ($v['centre'] === '') return ['ok' => false, 'code' => 'invalid', 'error' => 'Your profile has no centre yet, so choose delivery, or ask the office to add your centre.'];
        } elseif ($how === 'delivery') {
            $v['address'] = preg_replace('/\s+/', ' ', trim((string) ($in['address'] ?? '')));
            $v['city'] = mb_substr(trim((string) ($in['city'] ?? '')), 0, 80);
            $v['state'] = mb_substr(trim((string) ($in['state'] ?? '')), 0, 40);
            if (mb_strlen($v['address']) < self::ADDRESS_MIN) return ['ok' => false, 'code' => 'invalid', 'error' => 'Write the delivery address in full: house number, street and a landmark.'];
            if (mb_strlen($v['address']) > self::ADDRESS_MAX) return ['ok' => false, 'code' => 'invalid', 'error' => 'The address is too long: at most ' . self::ADDRESS_MAX . ' characters.'];
            if (mb_strlen($v['city']) < 2 || mb_strlen($v['state']) < 2) return ['ok' => false, 'code' => 'invalid', 'error' => 'Add the town or city and the state.'];
        } else {
            return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose to collect it at your centre or to have it delivered.'];
        }
        if (preg_match('~https?://|www\.~i', $v['address'] . ' ' . $v['note'])) return ['ok' => false, 'code' => 'invalid', 'error' => 'Keep links out of the address and the note.'];

        $pdo = Database::pdo(); $now = self::now();
        if ($was) {
            $pdo->prepare("UPDATE holiday_gift_claims SET how = ?, centre = ?, address = ?, city = ?, state = ?, phone = ?, note = ?, changed_at = ? WHERE id = ? AND status = 'claimed'")
                ->execute([$v['how'], $v['centre'], $v['address'], $v['city'], $v['state'], $v['phone'], $v['note'], $now, $was['id']]);
        } else {
            try {
                $pdo->prepare('INSERT INTO holiday_gift_claims (season, user_id, how, centre, address, city, state, phone, note, status, claimed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([self::SEASON, $uid, $v['how'], $v['centre'], $v['address'], $v['city'], $v['state'], $v['phone'], $v['note'], 'claimed', $now]);
            } catch (Throwable $e) {
                return ['ok' => false, 'code' => 'twice', 'error' => 'You have already claimed your gift.'];   // a second tab, at the same moment
            }
        }
        /* How, never where: an address does not belong in the audit log. */
        AdminAudit::log('engage', $was ? 'holiday_gift.change' : 'holiday_gift.claim', 'user:' . $uid, self::LABEL . ': ' . ($v['how'] === 'pickup' ? 'collect at ' . $v['centre'] : 'delivery'), null, self::emailOf($uid));
        return ['ok' => true, 'claim' => self::mine($uid)];
    }

    private static function emailOf(int $uid): string
    {
        try { $st = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$uid]); return strtolower(trim((string) ($st->fetchColumn() ?: ''))); }
        catch (Throwable $e) { return ''; }
    }

    /** Staff: claimed → ready → handed, or cancelled with a reason. Nobody moves their own gift. */
    public static function move(int $id, string $to, string $actor, string $note = ''): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM holiday_gift_claims WHERE id = ?'); $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return ['ok' => false, 'code' => 'not_found', 'error' => 'No such claim.'];
        $actor = strtolower(trim($actor));
        if ($actor !== '' && $actor === self::emailOf((int) $c['user_id'])) return ['ok' => false, 'code' => 'own', 'error' => 'Somebody else handles your own gift.'];
        $note = mb_substr(trim($note), 0, self::NOTE_MAX);
        $from = (string) $c['status'];
        $allowed = ['ready' => ['claimed'], 'handed' => ['claimed', 'ready'], 'cancelled' => ['claimed', 'ready']];
        if (!isset($allowed[$to]) || !in_array($from, $allowed[$to], true)) return ['ok' => false, 'code' => 'state', 'error' => 'That gift is ' . $from . ': it cannot be marked ' . $to . '.'];
        if ($to === 'cancelled' && mb_strlen($note) < 3) return ['ok' => false, 'code' => 'invalid', 'error' => 'Say why it is cancelled: the member sees it.'];
        $now = self::now();
        $set = match ($to) {
            'ready' => ['ready_by = ?, ready_at = ?', [$actor, $now]],
            'handed' => ['handed_by = ?, handed_at = ?', [$actor, $now]],
            default => ['ready_by = ready_by', []],
        };
        $n = Database::pdo()->prepare("UPDATE holiday_gift_claims SET status = ?, staff_note = ?, {$set[0]} WHERE id = ? AND status = ?");
        $n->execute(array_merge([$to, $note !== '' ? $note : (string) $c['staff_note']], $set[1], [$id, $from]));
        if ($n->rowCount() !== 1) return ['ok' => false, 'code' => 'state', 'error' => 'Someone else changed it a moment ago. Reload and look again.'];
        AdminAudit::log('engage', 'holiday_gift.' . $to, 'user:' . $c['user_id'], self::LABEL . ': ' . $from . ' → ' . $to . ($note !== '' ? ' (' . $note . ')' : ''), null, $actor);
        return ['ok' => true];
    }

    /**
     * The tracking (admins): one row per active member account, and the totals.
     * signed_in: the first Lagos day they were seen during the window, or ''.
     * profile_done_at: when the profile was finished (setup_at), only if it is complete now.
     */
    public static function report(): array
    {
        self::ensure();
        if (class_exists('MemberVisits')) MemberVisits::ensure();
        [$o, $c] = self::window();
        $pdo = Database::pdo();
        $users = $pdo->query("SELECT u.id, u.name, u.email, p.centre, p.setup_at FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id
                              WHERE u.role = 'member' AND (u.status = 'active' OR u.status IS NULL OR u.status = '') ORDER BY u.name")->fetchAll(PDO::FETCH_ASSOC);
        $seen = [];
        try {
            $st = $pdo->prepare('SELECT user_id, MIN(day) AS d FROM member_visits WHERE day >= ? AND day <= ? GROUP BY user_id');
            $st->execute([$o, $c]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $seen[(int) $r['user_id']] = (string) $r['d'];
        } catch (Throwable $e) {}
        /* A profile is finished when both parts are: the profile (setup_at) and the essentials, whose first saving is audited (MemberSetup, ADR 0107). */
        $ess = [];
        try {
            foreach ($pdo->query("SELECT target, MAX(created_at) AS at FROM lms_audit WHERE action = 'profile_essentials' GROUP BY target")->fetchAll(PDO::FETCH_ASSOC) as $r)
                if (preg_match('/^user:(\d+)$/', (string) $r['target'], $m)) $ess[(int) $m[1]] = substr((string) $r['at'], 0, 10);
        } catch (Throwable $e) {}
        $claims = [];
        $st = $pdo->prepare('SELECT * FROM holiday_gift_claims WHERE season = ?'); $st->execute([self::SEASON]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $claims[(int) $r['user_id']] = self::shape($r);

        $rows = []; $t = ['members' => 0, 'signed_in' => 0, 'profile_complete' => 0, 'completed_in_window' => 0, 'claimed' => 0, 'claimed_waiting' => 0, 'ready' => 0, 'handed' => 0, 'cancelled' => 0, 'pickup' => 0, 'delivery' => 0];
        $byCentre = [];
        foreach ($users as $u) {
            $uid = (int) $u['id'];
            $done = MemberSetup::complete($uid);
            $doneAt = $done ? max(substr((string) ($u['setup_at'] ?? ''), 0, 10), $ess[$uid] ?? '') : '';
            $cl = $claims[$uid] ?? null;
            $centre = trim((string) ($u['centre'] ?? '')) ?: 'No centre';
            $row = ['user_id' => $uid, 'name' => (string) $u['name'], 'centre' => $centre, 'signed_in' => $seen[$uid] ?? '',
                    'profile_complete' => $done, 'profile_done_at' => $doneAt, 'status' => $cl['status'] ?? '', 'claim' => $cl];
            $rows[] = $row;
            $t['members']++;
            $b = &$byCentre[$centre];
            $b ??= ['centre' => $centre, 'members' => 0, 'signed_in' => 0, 'profile_complete' => 0, 'claimed' => 0, 'handed' => 0];
            $b['members']++;
            if ($row['signed_in'] !== '') { $t['signed_in']++; $b['signed_in']++; }
            if ($done) { $t['profile_complete']++; $b['profile_complete']++; if ($doneAt >= $o && $doneAt <= $c) $t['completed_in_window']++; }
            if ($cl && $cl['status'] !== 'cancelled') { $t['claimed']++; $b['claimed']++; $t[$cl['how']]++; }
            if ($cl) $t[$cl['status'] === 'claimed' ? 'claimed_waiting' : $cl['status']]++;
            if ($cl && $cl['status'] === 'handed') $b['handed']++;
            unset($b);
        }
        ksort($byCentre);
        return ['season' => self::LABEL, 'opens' => $o, 'closes' => $c, 'open' => self::isOpen(), 'totals' => $t, 'centres' => array_values($byCentre), 'rows' => $rows];
    }

    /** The CSV for packing and delivery, and for following up: every member, claimed or not. */
    public static function csv(): string
    {
        $r = self::report();
        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Name', 'Centre', 'Signed in during the window', 'Profile complete', 'Profile finished on', 'Gift', 'How', 'Collect at', 'Address', 'City', 'State', 'Phone', 'Member note', 'Claimed at', 'Office note']);
        foreach ($r['rows'] as $x) {
            $c = $x['claim'] ?? [];
            /* A spreadsheet must not run what a member typed (=, +, -, @ at the start). */
            $safe = static fn($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
            fputcsv($h, array_map($safe, [$x['name'], $x['centre'], $x['signed_in'] ?: 'No', $x['profile_complete'] ? 'Yes' : 'No', $x['profile_done_at'],
                $c ? ucfirst((string) $c['status']) : 'Not claimed', $c ? ($c['how'] === 'pickup' ? 'Collect' : 'Delivery') : '', $c['centre'] ?? '', $c['address'] ?? '',
                $c['city'] ?? '', $c['state'] ?? '', $c['phone'] ?? '', $c['note'] ?? '', $c['claimed_at'] ?? '', $c['staff_note'] ?? '']));
        }
        rewind($h); $out = (string) stream_get_contents($h); fclose($h);
        return $out;
    }

    /** Who has claimed (not cancelled), as a set of ids: the Engage list rule 'gift_unclaimed' keeps everyone else. */
    public static function claimedIds(): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT user_id FROM holiday_gift_claims WHERE season = ? AND status <> 'cancelled'"); $st->execute([self::SEASON]);
        return array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** One line the campaign AI may use (EngageCampaigns::brief): only while claims are open or about to be. */
    public static function fact(string $from, string $to): ?string
    {
        [$o, $c] = self::window();
        if ($to < $o || $from > $c) return null;
        return 'every member can claim a holiday gift on their portal from ' . self::day($o) . ' to ' . self::day($c)
            . ': sign in, finish their profile if asked, and choose to collect it at their centre or have it delivered; claiming also unlocks their season\'s card and badge';
    }

    public static function day(string $d): string
    {
        $t = strtotime($d . ' 12:00:00');
        return $t ? date('l j F', $t) : $d;
    }
}
