<?php
/**
 * lib/EngageBroadcasts.php — one-off messages the team writes for a list of members.
 *
 * A broadcast is written (by a person, or drafted by AI for a person to edit), aimed at a list
 * (EngageLists), given a day and a time, and approved by a SECOND person before anything goes.
 * Each member gets it once, at that time in their own zone (or Lagos time for "everyone at once"),
 * never in quiet hours, on the channels they chose, within every limit EngageGuard keeps.
 *
 * Every copy is the member's own: {first}, {centre}, {project}, {months}, {track} are filled from
 * their record, one true sentence about them is added (EngagePersonal::line), and with
 * AV_ENGAGE_AI = personalise the whole message is rewritten for them from their facts, with checks
 * (EngageAi::personalise); a rewrite that fails a check is dropped and the written copy goes.
 */
declare(strict_types=1);

final class EngageBroadcasts
{
    public const CHANNELS = ['portal', 'email', 'sms', 'whatsapp'];
    /** What EngagePersonal::render fills in. {portal} is the portal link; {year} the member's year (ADR 0097). */
    public const PLACEHOLDERS = ['first', 'centre', 'project', 'months', 'track', 'year', 'portal'];
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS engage_broadcasts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title VARCHAR(140) NOT NULL DEFAULT '',
            body TEXT,
            sms_body VARCHAR(480) NOT NULL DEFAULT '',
            url VARCHAR(500) NOT NULL DEFAULT '',
            cta VARCHAR(60) NOT NULL DEFAULT '',
            list_id INTEGER NOT NULL DEFAULT 0,
            channels VARCHAR(60) NOT NULL DEFAULT 'portal,email',
            send_on VARCHAR(10) NOT NULL DEFAULT '',
            send_at VARCHAR(5) NOT NULL DEFAULT '09:00',
            zone VARCHAR(8) NOT NULL DEFAULT 'member',
            personalise INTEGER NOT NULL DEFAULT 1,
            season VARCHAR(30) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'draft',
            created_by VARCHAR(160) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            approved_by VARCHAR(160) NOT NULL DEFAULT '',
            approved_at VARCHAR(32) NOT NULL DEFAULT '',
            sent_count INTEGER NOT NULL DEFAULT 0,
            finished_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        try { Database::execSchema(Database::pdo(), 'CREATE INDEX IF NOT EXISTS ix_engage_bcast_status ON engage_broadcasts(status, send_on)'); } catch (Throwable $e) {}
    }

    private static function row(array $r): array
    {
        $r['id'] = (int) $r['id']; $r['list_id'] = (int) $r['list_id']; $r['campaign_id'] = (int) ($r['campaign_id'] ?? 0); $r['personalise'] = (int) $r['personalise']; $r['sent_count'] = (int) $r['sent_count'];
        $r['channels'] = array_values(array_intersect(self::CHANNELS, explode(',', (string) $r['channels'])));
        $r['body'] = (string) $r['body'];
        return $r;
    }

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM engage_broadcasts WHERE id = ?'); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::row($r) : null;
    }

    public static function all(int $limit = 40): array
    {
        self::ensure();
        $st = Database::pdo()->query('SELECT * FROM engage_broadcasts ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        return array_map([self::class, 'row'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function clean(array $in): array
    {
        $title = trim(mb_substr((string) ($in['title'] ?? ''), 0, 140));
        $body = trim(str_replace("\r", '', mb_substr((string) ($in['body'] ?? ''), 0, 4000)));
        $sms = trim(mb_substr((string) ($in['sms_body'] ?? ''), 0, 480));
        $url = trim((string) ($in['url'] ?? ''));
        $on = trim((string) ($in['send_on'] ?? ''));
        $at = trim((string) ($in['send_at'] ?? '09:00'));
        $ch = array_values(array_intersect(self::CHANNELS, array_map('trim', is_array($in['channels'] ?? null) ? $in['channels'] : explode(',', (string) ($in['channels'] ?? 'portal,email')))));
        if (!in_array('portal', $ch, true)) array_unshift($ch, 'portal');   // the portal copy is the record
        $err = '';
        if ($title === '') $err = 'Give the broadcast a heading.';
        elseif (mb_strlen($body) < 20) $err = 'Write the message (at least a sentence).';
        elseif ($url !== '' && $url !== '{portal}' && !preg_match('~^(/|https://)~', $url)) $err = 'The link must be {portal}, or start with / or https://.';
        elseif ($on !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $on)) $err = 'Pick the day it goes.';
        elseif (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at)) $err = 'Pick a time like 09:00.';
        elseif (preg_match('/\{(?!(?:' . implode('|', self::PLACEHOLDERS) . ')\})[a-z_]+\}/', $title . $body . $sms, $m)) $err = 'Unknown placeholder ' . $m[0] . '. Use {' . implode('}, {', self::PLACEHOLDERS) . '}.';
        elseif (preg_match('/\[[^\]\n]{2,80}\]/u', $title . "\n" . $body . "\n" . $sms, $m)) $err = 'Fill in ' . $m[0] . ' before saving: words in square brackets are for you to replace.';
        elseif (EngageLists::get((int) ($in['list_id'] ?? 0)) === null) $err = 'Pick a list.';
        return ['err' => $err, 'v' => [
            'title' => $title, 'body' => $body, 'sms_body' => $sms, 'url' => $url, 'cta' => trim(mb_substr((string) ($in['cta'] ?? ''), 0, 60)),
            'list_id' => (int) ($in['list_id'] ?? 0), 'channels' => implode(',', $ch), 'send_on' => $on, 'send_at' => $at,
            'zone' => in_array($in['zone'] ?? 'member', ['lagos', 'best'], true) ? (string) $in['zone'] : 'member', 'personalise' => !empty($in['personalise']) ? 1 : 0,
            'season' => preg_replace('/[^a-z_]/', '', (string) ($in['season'] ?? '')),
        ]];
    }

    /** Create ($id 0) or edit a draft. Editing an approved broadcast sends it back to draft. */
    public static function save(int $id, array $in, string $by): array
    {
        self::ensure();
        $c = self::clean($in);
        if ($c['err'] !== '') return ['ok' => false, 'error' => $c['err']];
        $v = $c['v'];
        $db = Database::pdo();
        if ($id > 0) {
            $b = self::get($id);
            if (!$b) return ['ok' => false, 'error' => 'That broadcast is gone.'];
            if (!in_array($b['status'], ['draft', 'approved'], true)) return ['ok' => false, 'error' => 'It has started sending, so it can no longer be edited.'];
            $db->prepare("UPDATE engage_broadcasts SET title=?, body=?, sms_body=?, url=?, cta=?, list_id=?, channels=?, send_on=?, send_at=?, zone=?, personalise=?, season=?, status='draft', approved_by='', approved_at='' WHERE id=?")
               ->execute([$v['title'], $v['body'], $v['sms_body'], $v['url'], $v['cta'], $v['list_id'], $v['channels'], $v['send_on'], $v['send_at'], $v['zone'], $v['personalise'], $v['season'], $id]);
        } else {
            $db->prepare('INSERT INTO engage_broadcasts (title, body, sms_body, url, cta, list_id, channels, send_on, send_at, zone, personalise, season, status, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
               ->execute([$v['title'], $v['body'], $v['sms_body'], $v['url'], $v['cta'], $v['list_id'], $v['channels'], $v['send_on'], $v['send_at'], $v['zone'], $v['personalise'], $v['season'], 'draft', mb_substr($by, 0, 160), Engage::stamp()]);
            $id = (int) $db->lastInsertId();
        }
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'broadcast.save', (string) $id, $v['title'], null, $by);
        return ['ok' => true, 'broadcast' => self::get($id)];
    }

    /** A second person approves. The writer cannot approve their own broadcast. */
    public static function approve(int $id, string $by): array
    {
        $b = self::get($id);
        if (!$b || $b['status'] !== 'draft') return ['ok' => false, 'error' => 'Only a draft can be approved.'];
        if (strcasecmp(trim($b['created_by']), trim($by)) === 0 && $b['created_by'] !== '' && !(class_exists('AdminRoles') && AdminRoles::soleSuperadmin($by))) return ['ok' => false, 'error' => 'Someone other than the writer must approve it.'];
        if ($b['send_on'] === '') return ['ok' => false, 'error' => 'Pick the day it goes before approving.'];
        if ($b['send_on'] < Engage::hqToday()) return ['ok' => false, 'error' => 'That day has passed. Pick a new day.'];
        Database::pdo()->prepare("UPDATE engage_broadcasts SET status='approved', approved_by=?, approved_at=? WHERE id=?")->execute([mb_substr($by, 0, 160), Engage::stamp(), $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'broadcast.approve', (string) $id, $b['title'], null, $by);
        return ['ok' => true, 'broadcast' => self::get($id)];
    }

    public static function cancel(int $id, string $by): array
    {
        $b = self::get($id);
        if (!$b || in_array($b['status'], ['sent', 'cancelled'], true)) return ['ok' => false, 'error' => 'Nothing to stop.'];
        Database::pdo()->prepare("UPDATE engage_broadcasts SET status='cancelled', finished_at=? WHERE id=?")->execute([Engage::stamp(), $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'broadcast.cancel', (string) $id, $b['title'] . ' after ' . $b['sent_count'] . ' sends', null, $by);
        return ['ok' => true, 'broadcast' => self::get($id)];
    }

    /** Whether this broadcast is due for this member now. $time: the member's own send time (EngageSmart::sendAt), else the broadcast's. */
    public static function dueFor(array $b, DateTimeImmutable $local, DateTimeImmutable $hq, ?string $time = null): bool
    {
        if (!in_array($b['status'], ['approved', 'sending'], true) || $b['send_on'] === '') return false;
        $at = $b['zone'] === 'lagos' ? $hq : $local;
        $day = $at->format('Y-m-d');
        if ($day < $b['send_on']) return false;
        if ($day === $b['send_on'] && $at->format('H:i') < ($time ?? $b['send_at'])) return false;
        /* Late by more than two days (a long outage): let it go rather than arrive out of place. */
        return $day <= (new DateTimeImmutable($b['send_on']))->modify('+2 days')->format('Y-m-d');
    }

    /** Broadcasts that may send this tick, each with its list's member ids. */
    public static function active(): array
    {
        self::ensure();
        $today = Engage::hqToday();
        $from = (new DateTimeImmutable($today))->modify('-3 days')->format('Y-m-d');
        $to = (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
        $st = Database::pdo()->prepare("SELECT * FROM engage_broadcasts WHERE status IN ('approved','sending') AND send_on >= ? AND send_on <= ? ORDER BY id");
        $st->execute([$from, $to]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $b = self::row($r);
            $b['ids'] = array_flip(array_map(static fn($m) => (int) $m['id'], EngageLists::members($b['list_id'])));
            /* A campaign's later messages skip members who already did what it asked (EngageSmart, ADR 0151). */
            $b['exit_on'] = 'none'; $b['since'] = ''; $b['first'] = true;
            if ($b['campaign_id'] > 0 && class_exists('EngageCampaigns') && ($c = EngageCampaigns::get($b['campaign_id']))) {
                $b['exit_on'] = (string) ($c['exit_on'] ?? 'none'); $b['since'] = (string) $c['starts_on'];
                $first = $c['messages'][0]['id'] ?? $b['id'];
                $b['first'] = (int) $first === $b['id'];
            }
            $out[] = $b;
        }
        return $out;
    }

    /** The member's own copy. */
    public static function message(array $b, int $uid, array $ctx, array $prefs): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $body = EngagePersonal::render($b['body'], $ctx);
        $line = EngagePersonal::line($ctx, 'broadcast');
        $ai = '';
        if ($b['personalise'] && EngageAi::mode() === 'personalise') $ai = EngageAi::personalise($body, $ctx, 'email');
        $text = $ai !== '' ? $ai : $body;
        $title = EngagePersonal::render($b['title'], $ctx);
        $sms = EngagePersonal::render($b['sms_body'] !== '' ? $b['sms_body'] : $text, $ctx);
        $esc = static fn(string $s): string => nl2br(htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
        $paras = array_map($esc, array_values(array_filter(array_map('trim', explode("\n\n", $text)))));
        if ($line !== '' && $ai === '') $paras[] = '<em>' . $esc($line) . '</em>';
        $url = $b['url'] === '' || $b['url'] === '{portal}' ? EngagePersonal::portalUrl() : (str_starts_with($b['url'], '/') ? $site . $b['url'] : $b['url']);
        return ['title' => $title, 'subject' => $title, 'text' => $text . ($line !== '' && $ai === '' ? "\n\n" . $line : ''), 'sms' => $sms,
            /* WhatsApp carries the member's tailored copy (or the written one with their line), not the short SMS text. */
            'wa' => $text . ($line !== '' && $ai === '' ? ' ' . $line : ''),
            'paras' => $paras, 'url' => Engage::trackUrl($uid, 'bcast', (string) $b['id'], $url),
            /* Engage::deliver makes the link again for each channel, so a click says where it came from. */
            'track' => ['bcast', (string) $b['id'], $url], 'cta' => $b['cta'] !== '' ? $b['cta'] : 'Open your portal',
            'unsub_url' => Engage::stopUrl($uid, 'email'), 'preheader' => mb_substr($text, 0, 110), 'portal' => true, 'season' => $b['season'],
            'channels_only' => $b['channels']];
    }

    /** After a tick: mark progress, and finish broadcasts whose window has closed everywhere. */
    public static function settle(array $sentById): void
    {
        $db = Database::pdo();
        foreach ($sentById as $id => $n) {
            if ($n > 0) $db->prepare("UPDATE engage_broadcasts SET sent_count = sent_count + ?, status = CASE WHEN status = 'approved' THEN 'sending' ELSE status END WHERE id = ?")->execute([$n, $id]);
        }
        $cut = (new DateTimeImmutable(Engage::hqToday()))->modify('-3 days')->format('Y-m-d');
        $st = $db->prepare("SELECT id, title, sent_count FROM engage_broadcasts WHERE status IN ('approved','sending') AND send_on < ?"); $st->execute([$cut]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $db->prepare("UPDATE engage_broadcasts SET status='sent', finished_at=? WHERE id=?")->execute([Engage::stamp(), $r['id']]);
            if (class_exists('Webhooks')) { try { Webhooks::dispatch('engage.broadcast.sent', ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'sends' => (int) $r['sent_count']]); } catch (Throwable $e) {} }
        }
    }
}
