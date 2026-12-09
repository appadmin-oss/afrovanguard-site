<?php
/**
 * lib/CommunityMail.php — the two emails the Team Chat sends by itself
 * (leadership, 2026-12-09):
 *
 *   1. A welcome. When a new member joins (a new active account on the org
 *      domain, so a new person in Team Chat), everyone already in the chat gets
 *      an email asking them to welcome the newcomer, the newcomer gets their own
 *      welcome, and the bot says hello in #general.
 *   2. A weekly compilation. Every Monday from 08:00 Lagos time, each chat
 *      member gets the past week's messages, channel by channel. Only the
 *      channels they can open: a private channel's messages go only to its
 *      members (and admins, who can open every channel).
 *
 * Both run from tasks/cron.php. Each member can turn either off from the link
 * in the email (signed, no sign-in needed) or in the chat's settings; both are
 * on by default. Both go as bulk mail (List-Unsubscribe), so they never spend
 * the sign-in-code allowance (Mailer::plan()).
 *
 * The watermark: the highest account id already welcomed is kept in meta. On
 * the very first run it is set to the newest account and nobody is welcomed,
 * so turning this on never mails the whole chat about every existing member.
 */
declare(strict_types=1);

final class CommunityMail
{
    public const PREF_WELCOME = 'community.mail.welcome';
    public const PREF_DIGEST  = 'community.mail.digest';
    private const KINDS = ['welcome' => self::PREF_WELCOME, 'digest' => self::PREF_DIGEST];

    /** Most newcomers named in one welcome email; the rest are counted. */
    public const NAME_MAX = 10;
    /** Most top-level messages shown per channel in the weekly email. */
    public const PER_CHANNEL = 15;
    public const DIGEST_DAY = 'Mon';
    public const DIGEST_HOUR = 8;
    public const TZ = 'Africa/Lagos';

    /** Test seam: the time "now" (null = real time). */
    public static ?DateTimeImmutable $now = null;

    private static function now(): DateTimeImmutable
    {
        return self::$now ?? new DateTimeImmutable('now', new DateTimeZone(self::TZ));
    }

    /* ── who is in the chat ─────────────────────────────────────────────── */

    /** Active people on the org domain, without the bot: everyone in Team Chat. */
    public static function members(int $afterId = 0): array
    {
        $domain = defined('AV_ORG_DOMAIN') ? strtolower((string) AV_ORG_DOMAIN) : 'afrovanguard.org.ng';
        $st = Database::pdo()->prepare("SELECT id, name, email FROM lms_users
            WHERE LOWER(email) LIKE ? AND status = 'active' AND email <> ? AND id > ? ORDER BY id");
        $st->execute(['%@' . $domain, Community::BOT_EMAIL, $afterId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function wants(int $uid, string $kind): bool
    {
        $key = self::KINDS[$kind] ?? null;
        return $key !== null && Prefs::get($uid, $key, '1') !== '0';
    }

    public static function setWants(int $uid, string $kind, bool $on): bool
    {
        $key = self::KINDS[$kind] ?? null;
        return $key !== null && $uid > 0 && Prefs::set($uid, $key, $on ? '1' : '0');
    }

    /* ── the signed "stop these emails" link ────────────────────────────── */

    public static function token(int $uid, string $kind): string
    {
        return substr(hash_hmac('sha256', 'community-mail|' . $uid . '|' . $kind, av_secret()), 0, 32);
    }

    public static function stopUrl(int $uid, string $kind): string
    {
        $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
        return $site . '/community/api.php?action=mail_stop&u=' . $uid . '&k=' . rawurlencode($kind) . '&t=' . self::token($uid, $kind);
    }

    /** Turn one kind off from an email link. → true when the link was genuine. */
    public static function stopByLink(int $uid, string $kind, string $token): bool
    {
        if ($uid <= 0 || !isset(self::KINDS[$kind]) || av_secret() === '') return false;
        if (!hash_equals(self::token($uid, $kind), $token)) return false;
        return self::setWants($uid, $kind, false);
    }

    private static function send(array $to, string $kind, string $subject, string $html): bool
    {
        $stop = self::stopUrl((int) $to['id'], $kind);
        return Mailer::send((string) $to['email'], $subject, $html, [
            'bulk' => true,
            'headers' => ['List-Unsubscribe' => '<' . $stop . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'],
        ]);
    }

    private static function footer(int $uid, string $kind): string
    {
        $what = $kind === 'welcome' ? 'when a new member joins Team Chat' : 'with the week in Team Chat, every Monday';
        return '<span style="font-size:12px;color:#6b7280">You get this ' . $what . '. <a href="' . e(self::stopUrl($uid, $kind)) . '">Stop these emails</a>.</span>';
    }

    /* ── 1. the welcome ─────────────────────────────────────────────────── */

    /**
     * Welcome everyone who joined since the last run. → ['new' => n, 'sent' => n].
     * The watermark moves BEFORE any mail goes, so two overlapping cron runs
     * cannot both welcome the same people.
     */
    public static function welcomeTick(): array
    {
        $mark = Database::metaGet('community_welcomed_through');
        if ($mark === null || $mark === '') {
            $all = self::members();
            Database::metaSet('community_welcomed_through', (string) ($all ? (int) end($all)['id'] : 0));
            return ['new' => 0, 'sent' => 0, 'started' => true];
        }
        $new = self::members((int) $mark);
        if (!$new) return ['new' => 0, 'sent' => 0];
        Database::metaSet('community_welcomed_through', (string) (int) end($new)['id']);

        $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
        $chat = $site . '/portal/#chat';
        $names = array_map(static fn($u) => trim((string) $u['name']) !== '' ? trim((string) $u['name']) : 'A new member', $new);
        $list = self::nameList($names);
        $sent = 0;

        // The newcomers: their own welcome.
        foreach ($new as $u) {
            if (!self::wants((int) $u['id'], 'welcome')) continue;
            $html = Mailer::shell('Welcome to the Afrovanguard community', [
                'Hi ' . e((string) $u['name']) . ',',
                'You are now in Team Chat, where Afrovanguard members talk every day. Say hello in #general: the others have just been told you have arrived.',
                'Every Monday you will also get an email with the week\'s conversations, so you never miss what was said.',
                self::footer((int) $u['id'], 'welcome'),
            ], ['text' => 'Say hello', 'url' => $chat], 'You are in Team Chat. Come and say hello.');
            if (self::send($u, 'welcome', 'Welcome to the Afrovanguard community', $html)) $sent++;
        }

        // Everyone else: please welcome them.
        $newIds = array_map(static fn($u) => (int) $u['id'], $new);
        $subject = 'Please welcome ' . self::nameList($names, 3) . ' to Afrovanguard';
        foreach (self::members() as $m) {
            if (in_array((int) $m['id'], $newIds, true) || !self::wants((int) $m['id'], 'welcome')) continue;
            $html = Mailer::shell('Say hello to ' . (count($new) === 1 ? 'our newest member' : 'our newest members'), [
                'Hi ' . e((string) $m['name']) . ',',
                e($list) . (count($new) === 1 ? ' has' : ' have') . ' just joined the Afrovanguard community.',
                'A word from you in Team Chat makes a new member feel at home. It takes a minute.',
                self::footer((int) $m['id'], 'welcome'),
            ], ['text' => 'Welcome them in Team Chat', 'url' => $chat], $list . ' just joined.');
            if (self::send($m, 'welcome', $subject, $html)) $sent++;
        }

        // And the bot says hello where everyone will see it.
        try {
            Community::chatSend(Community::botId(), '👋 Please welcome ' . $list . ', who ' . (count($new) === 1 ? 'has' : 'have') . ' just joined the community. Say hello!', 'general');
        } catch (Throwable $e) { error_log('[community mail] welcome post: ' . $e->getMessage()); }

        if (class_exists('Events')) { try { Events::emit('community.welcomed', ['user_ids' => $newIds, 'emails' => $sent]); } catch (Throwable $e) {} }
        return ['new' => count($new), 'sent' => $sent];
    }

    /** "Ada", "Ada and Tunde", "Ada, Tunde and Bisi", "Ada, Tunde and 4 others". */
    public static function nameList(array $names, int $max = self::NAME_MAX): string
    {
        $names = array_values($names);
        $n = count($names);
        if ($n === 0) return '';
        if ($n > $max) return implode(', ', array_slice($names, 0, $max)) . ' and ' . ($n - $max) . ' other' . ($n - $max === 1 ? '' : 's');
        if ($n === 1) return $names[0];
        return implode(', ', array_slice($names, 0, -1)) . ' and ' . $names[$n - 1];
    }

    /* ── 2. the weekly compilation ──────────────────────────────────────── */

    /** The Monday this week's compilation belongs to (Y-m-d, Lagos), or null before it is due. */
    public static function dueWeek(): ?string
    {
        $now = self::now();
        $monday = $now->format('D') === 'Mon' ? $now : $now->modify('last monday');
        $due = $monday->setTime(self::DIGEST_HOUR, 0);
        return $now >= $due ? $monday->format('Y-m-d') : null;
    }

    /**
     * The week's messages, grouped by channel: [channel => ['label', 'total', 'messages' => [...]]].
     * From the Monday before $week 00:00 to $week 00:00, Lagos time. Deleted
     * messages are left out; replies are counted on their message, not listed.
     */
    public static function compile(string $week): array
    {
        $tz = new DateTimeZone(self::TZ);
        $end = new DateTimeImmutable($week . ' 00:00', $tz);
        $from = $end->modify('-7 days')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $to = $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $db = Database::pdo();
        $st = $db->prepare("SELECT c.id, c.channel, c.body, c.created_at, c.parent_id, u.name AS author
            FROM community_chat c LEFT JOIN lms_users u ON u.id = c.author_id
            WHERE c.created_at >= ? AND c.created_at < ? AND COALESCE(c.deleted, 0) = 0 ORDER BY c.id");
        $st->execute([$from, $to]);
        $labels = Community::allChannelLabels();
        $out = [];
        $replies = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $ch = (string) $r['channel'];
            // A channel that is no longer listed (a deleted private channel, say) would
            // read as public to canAccessChannel(); its messages are left out instead.
            if (!isset($labels[$ch])) continue;
            $out[$ch] ??= ['label' => $labels[$ch], 'total' => 0, 'messages' => []];
            $out[$ch]['total']++;
            if ((int) $r['parent_id'] > 0) { $replies[(int) $r['parent_id']] = ($replies[(int) $r['parent_id']] ?? 0) + 1; continue; }
            $out[$ch]['messages'][] = [
                'id' => (int) $r['id'], 'author' => (string) ($r['author'] ?? 'A member'), 'body' => (string) $r['body'],
                'at' => (new DateTimeImmutable((string) $r['created_at'], new DateTimeZone('UTC')))->setTimezone($tz)->format('D j M, g:ia'),
                'replies' => 0,
            ];
        }
        foreach ($out as $ch => $g) foreach ($g['messages'] as $i => $m) $out[$ch]['messages'][$i]['replies'] = $replies[$m['id']] ?? 0;
        return array_filter($out, static fn($g) => $g['total'] > 0);
    }

    /** The email body for one reader: only channels they can open. Null when there is nothing for them. */
    public static function digestHtml(array $member, array $compiled, string $week): ?string
    {
        $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
        $rows = [];
        $total = 0;
        foreach ($compiled as $ch => $g) {
            if (!Community::canAccessChannel((int) $member['id'], (string) $ch)) continue;
            $total += $g['total'];
            $shown = array_slice($g['messages'], -self::PER_CHANNEL);
            $items = '';
            foreach ($shown as $m) {
                $body = mb_strlen($m['body']) > 400 ? mb_substr($m['body'], 0, 400) . '…' : $m['body'];
                $items .= '<p style="margin:0 0 10px"><b>' . e($m['author']) . '</b> <span style="color:#6b7280;font-size:12px">' . e($m['at']) . '</span><br>'
                    . nl2br(e($body))
                    . ($m['replies'] > 0 ? '<br><span style="color:#6b7280;font-size:12px">' . $m['replies'] . ' repl' . ($m['replies'] === 1 ? 'y' : 'ies') . '</span>' : '') . '</p>';
            }
            $more = count($g['messages']) - count($shown);
            if ($more > 0) $items .= '<p style="margin:0;font-size:13px"><a href="' . e($site . '/portal/#chat') . '">' . $more . ' earlier message' . ($more === 1 ? '' : 's') . ' in #' . e($g['label']) . '</a></p>';
            if ($items === '') continue;
            $rows[] = Mailer::panel('#' . $g['label'] . ' · ' . $g['total'] . ' message' . ($g['total'] === 1 ? '' : 's'), $items);
        }
        if (!$rows) return null;
        $intro = 'Hi ' . e((string) $member['name']) . ', here is what was said in Team Chat last week: ' . $total . ' message' . ($total === 1 ? '' : 's') . '.';
        return Mailer::shell('The week in Team Chat', array_merge([$intro], $rows, [self::footer((int) $member['id'], 'digest')]),
            ['text' => 'Open Team Chat', 'url' => $site . '/portal/#chat'], $total . ' messages in Team Chat last week.');
    }

    /** Once a week, from Monday 08:00 Lagos: email everyone who wants it. → ['week', 'sent'] or ['sent' => 0]. */
    public static function digestTick(): array
    {
        $week = self::dueWeek();
        if ($week === null || Database::metaGet('community_digest_week') === $week) return ['sent' => 0];
        Database::metaSet('community_digest_week', $week);       // claim first: one run per week
        $compiled = self::compile($week);
        if (!$compiled) return ['week' => $week, 'sent' => 0, 'quiet' => true];
        $subject = 'The week in Team Chat · ' . (new DateTimeImmutable($week))->modify('-7 days')->format('j M') . ' to ' . (new DateTimeImmutable($week))->modify('-1 day')->format('j M');
        $sent = 0;
        foreach (self::members() as $m) {
            if (!self::wants((int) $m['id'], 'digest')) continue;
            $html = self::digestHtml($m, $compiled, $week);
            if ($html !== null && self::send($m, 'digest', $subject, $html)) $sent++;
        }
        if (class_exists('Events')) { try { Events::emit('community.digest.sent', ['week' => $week, 'emails' => $sent]); } catch (Throwable $e) {} }
        return ['week' => $week, 'sent' => $sent];
    }
}
