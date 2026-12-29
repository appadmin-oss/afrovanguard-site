<?php
/**
 * lib/EngageCampaigns.php — a campaign: a series of messages to one list, drafted whole by AI.
 *
 * The team gives a goal (or none: bring quiet members back), a list, the channels, the first day
 * and how many messages how far apart. EngageAi::campaign writes the lot: a name, the approach,
 * and each message's heading, text, SMS/WhatsApp text and button, from what is true about the
 * list (its size and engagement mix), the seasons and the events coming up.
 *
 * Each message becomes an ordinary broadcast (EngageBroadcasts, campaign_id set), so everything
 * broadcasts already do holds: each member's own copy and time zone, quiet hours, their chosen
 * channels, every limit in EngageGuard, the send log that never sends twice. Any message can be
 * edited in Broadcasts; an edited one waits for approval again.
 *
 * Nothing goes until a SECOND person approves the campaign (the writer cannot, as for any
 * broadcast; ADR 0118's one-admin exception applies through EngageBroadcasts::approve). Stopping
 * a campaign stops every message not yet sent.
 */
declare(strict_types=1);

final class EngageCampaigns
{
    public const MIN = 2;
    public const MAX = 8;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        EngageBroadcasts::ensure();
        $db = Database::pdo();
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS engage_campaigns (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(120) NOT NULL DEFAULT '',
            goal TEXT,
            approach VARCHAR(300) NOT NULL DEFAULT '',
            list_id INTEGER NOT NULL DEFAULT 0,
            channels VARCHAR(60) NOT NULL DEFAULT 'portal,email',
            starts_on VARCHAR(10) NOT NULL DEFAULT '',
            every_days INTEGER NOT NULL DEFAULT 7,
            send_at VARCHAR(5) NOT NULL DEFAULT '10:00',
            status VARCHAR(12) NOT NULL DEFAULT 'draft',
            created_by VARCHAR(160) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            approved_by VARCHAR(160) NOT NULL DEFAULT '',
            approved_at VARCHAR(32) NOT NULL DEFAULT '',
            stopped_by VARCHAR(160) NOT NULL DEFAULT '',
            stopped_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        try {
            if (!Database::columnExists('engage_broadcasts', 'campaign_id')) Database::execSchema($db, 'ALTER TABLE engage_broadcasts ADD COLUMN campaign_id INTEGER NOT NULL DEFAULT 0');
        } catch (Throwable $e) { /* added by migration 0065 on a database this user cannot alter */ }
        /* What ends the campaign for a member (EngageSmart::EXITS, ADR 0151, migration 0080). */
        try {
            if (!Database::columnExists('engage_campaigns', 'exit_on')) Database::execSchema($db, "ALTER TABLE engage_campaigns ADD COLUMN exit_on VARCHAR(12) NOT NULL DEFAULT 'click'");
        } catch (Throwable $e) {}
    }

    /** The send days: the first, then every $every days. */
    public static function days(string $start, int $n, int $every): array
    {
        $out = []; $d = new DateTimeImmutable($start);
        for ($i = 0; $i < $n; $i++) { $out[] = $d->format('Y-m-d'); $d = $d->modify('+' . $every . ' days'); }
        return $out;
    }

    /** Facts the AI may use: the list as it is now, and what is coming up over the campaign's days. */
    public static function brief(string $goal, int $listId, array $days, string $exitOn = 'none'): array
    {
        $list = EngageLists::get($listId) ?? ['name' => 'members', 'description' => ''];
        $levels = [];
        foreach (EngageLists::members($listId) as $m) {
            $k = EngageLevels::levelOf((int) $m['id']) ?: 'active';
            $levels[$k] = ($levels[$k] ?? 0) + 1;
        }
        $ahead = [];
        try {
            foreach (EngageLibrary::upcoming($days[0], max(14, (int) ((strtotime(end($days)) - strtotime($days[0])) / 86400) + 7)) as $s) $ahead[] = $s['label'] . ' season from ' . $s['from'];
        } catch (Throwable $e) {}
        try {
            foreach (Engage::gather(Engage::digestWeek(new DateTimeImmutable($days[0], new DateTimeZone(Engage::HQ_TZ)))) as $sec) {
                if (($sec['heading'] ?? '') !== 'Coming up' && ($sec['heading'] ?? '') !== 'Where help is needed') continue;
                foreach ($sec['items'] as $it) $ahead[] = ($sec['heading'] === 'Coming up' ? 'event: ' : 'help needed: ') . $it['title'] . ($it['note'] !== '' ? ' (' . $it['note'] . ')' : '');
            }
        } catch (Throwable $e) {}
        try { if (class_exists('HolidayGift') && ($g = HolidayGift::fact($days[0], end($days)))) array_unshift($ahead, $g); } catch (Throwable $e) {}
        return ['goal' => $goal, 'days' => $days, 'ahead' => array_slice($ahead, 0, 10), 'exit_on' => $exitOn, 'lessons' => EngageSmart::lessons(),
            'audience' => ['name' => (string) $list['name'], 'description' => (string) ($list['description'] ?? ''), 'count' => array_sum($levels), 'levels' => $levels]];
    }

    /** Draft a whole campaign with AI. Saved as drafts; nothing is sent until a second person approves. */
    public static function draft(array $in, string $by): array
    {
        self::ensure();
        $goal = trim(mb_substr((string) ($in['goal'] ?? ''), 0, 500));
        $listId = (int) ($in['list_id'] ?? 0);
        $n = (int) ($in['messages'] ?? 4);
        $every = (int) ($in['every_days'] ?? 7);
        $start = trim((string) ($in['starts_on'] ?? ''));
        $at = trim((string) ($in['send_at'] ?? '10:00'));
        $ch = array_values(array_intersect(EngageBroadcasts::CHANNELS, array_map('trim', is_array($in['channels'] ?? null) ? $in['channels'] : explode(',', (string) ($in['channels'] ?? 'portal,email')))));
        if (!in_array('portal', $ch, true)) array_unshift($ch, 'portal');
        if (EngageLists::get($listId) === null) return ['ok' => false, 'error' => 'Pick a list.'];
        if ($n < self::MIN || $n > self::MAX) return ['ok' => false, 'error' => 'A campaign has ' . self::MIN . ' to ' . self::MAX . ' messages.'];
        if ($every < 1 || $every > 30) return ['ok' => false, 'error' => 'Space the messages 1 to 30 days apart.'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || $start <= Engage::hqToday()) return ['ok' => false, 'error' => 'Pick a first day after today, so there is time to approve it.'];
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at)) return ['ok' => false, 'error' => 'Pick a time like 10:00.'];
        $exit = (string) ($in['exit_on'] ?? 'click');
        if (!isset(EngageSmart::EXITS[$exit])) return ['ok' => false, 'error' => 'Choose when a member stops getting the campaign.'];
        $zone = ($in['timing'] ?? 'best') === 'fixed' ? 'member' : 'best';
        if (!EngageAi::available()) return ['ok' => false, 'error' => 'AI for member messages is off. Turn it on in System → Member messages.'];

        $days = self::days($start, $n, $every);
        $ai = EngageAi::campaign(self::brief($goal, $listId, $days, $exit), $n);
        if (empty($ai['ok'])) return ['ok' => false, 'error' => (string) $ai['error']];

        $db = Database::pdo();
        $db->beginTransaction();
        try {
            $db->prepare('INSERT INTO engage_campaigns (name, goal, approach, list_id, channels, starts_on, every_days, send_at, status, created_by, created_at, exit_on) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
               ->execute([mb_substr($ai['name'], 0, 120), $goal, $ai['approach'], $listId, implode(',', $ch), $start, $every, $at, 'draft', mb_substr($by, 0, 160), Engage::stamp(), $exit]);
            $id = (int) $db->lastInsertId();
            foreach ($ai['messages'] as $i => $m) {
                $r = EngageBroadcasts::save(0, ['title' => $m['title'], 'body' => $m['body'], 'sms_body' => $m['sms'], 'cta' => $m['cta'], 'url' => '{portal}',
                    'list_id' => $listId, 'channels' => $ch, 'send_on' => $days[$i], 'send_at' => $at, 'zone' => $zone, 'personalise' => 1], $by);
                if (empty($r['ok'])) throw new RuntimeException('Message ' . ($i + 1) . ': ' . $r['error']);
                $db->prepare('UPDATE engage_broadcasts SET campaign_id = ? WHERE id = ?')->execute([$id, (int) $r['broadcast']['id']]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'The draft could not be saved. ' . $e->getMessage()];
        }
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'campaign.draft', (string) $id, $ai['name'] . ' · ' . $n . ' messages from ' . $start, null, $by);
        return ['ok' => true, 'campaign' => self::get($id)];
    }

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM engage_campaigns WHERE id = ?'); $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return null;
        $st = Database::pdo()->prepare('SELECT id FROM engage_broadcasts WHERE campaign_id = ? ORDER BY send_on, id'); $st->execute([$id]);
        $c['messages'] = array_values(array_filter(array_map(static fn($b) => EngageBroadcasts::get((int) $b), $st->fetchAll(PDO::FETCH_COLUMN))));
        $c['id'] = (int) $c['id']; $c['list_id'] = (int) $c['list_id']; $c['every_days'] = (int) $c['every_days'];
        $c['channels'] = explode(',', (string) $c['channels']);
        $c['exit_on'] = isset(EngageSmart::EXITS[(string) ($c['exit_on'] ?? '')]) ? (string) $c['exit_on'] : 'none';
        $c['sent'] = array_sum(array_column($c['messages'], 'sent_count'));
        /* Live: a message edited after approval is a draft again; all sent or stopped is finished. */
        $states = array_column($c['messages'], 'status');
        if ($c['status'] === 'approved' && $states && !array_diff($states, ['sent', 'cancelled'])) $c['status'] = 'done';
        $c['waiting'] = count(array_filter($states, static fn($s) => $s === 'draft'));
        return $c;
    }

    public static function all(int $limit = 10): array
    {
        self::ensure();
        $ids = Database::pdo()->query('SELECT id FROM engage_campaigns ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)))->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter(array_map(static fn($i) => self::get((int) $i), $ids)));
    }

    /** A second person approves every message still waiting. The writer cannot. */
    public static function approve(int $id, string $by): array
    {
        $c = self::get($id);
        if (!$c || in_array($c['status'], ['cancelled', 'done'], true)) return ['ok' => false, 'error' => 'That campaign cannot be approved.'];
        $mine = strcasecmp(trim($c['created_by']), trim($by)) === 0 && $c['created_by'] !== '';
        if ($mine && !(class_exists('AdminRoles') && AdminRoles::soleSuperadmin($by))) return ['ok' => false, 'error' => 'Someone other than the person who drafted it must approve it.'];
        $wait = array_values(array_filter($c['messages'], static fn($b) => $b['status'] === 'draft'));
        if (!$wait) return ['ok' => false, 'error' => 'Nothing in it is waiting for approval.'];
        /* Checked for every message before any is approved, so a refusal never leaves the campaign half approved. */
        if (!(class_exists('AdminRoles') && AdminRoles::soleSuperadmin($by))) foreach ($wait as $b) if (EngageBroadcasts::touchedBy($b, $by)) return ['ok' => false, 'error' => '“' . $b['title'] . '” was last changed by you, so someone else must approve it.'];
        foreach ($wait as $b) if ($b['send_on'] < Engage::hqToday()) return ['ok' => false, 'error' => '“' . $b['title'] . '” was due on ' . $b['send_on'] . ', which has passed. Change its day in Broadcasts first.'];
        $done = 0;
        foreach ($wait as $b) {
            $r = EngageBroadcasts::approve((int) $b['id'], $by);
            if (empty($r['ok'])) return ['ok' => false, 'error' => '“' . $b['title'] . '”: ' . $r['error'] . ($done ? " ($done approved before it.)" : '')];
            $done++;
        }
        Database::pdo()->prepare("UPDATE engage_campaigns SET status = 'approved', approved_by = ?, approved_at = ? WHERE id = ?")->execute([mb_substr($by, 0, 160), Engage::stamp(), $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'campaign.approve', (string) $id, $c['name'] . ' · ' . $done . ' messages', null, $by);
        return ['ok' => true, 'campaign' => self::get($id)];
    }

    /** Stop every message not yet sent. */
    public static function cancel(int $id, string $by): array
    {
        $c = self::get($id);
        if (!$c || in_array($c['status'], ['cancelled', 'done'], true)) return ['ok' => false, 'error' => 'Nothing to stop.'];
        $n = 0;
        foreach ($c['messages'] as $b) if (in_array($b['status'], ['draft', 'approved', 'sending'], true) && !empty(EngageBroadcasts::cancel((int) $b['id'], $by)['ok'])) $n++;
        Database::pdo()->prepare("UPDATE engage_campaigns SET status = 'cancelled', stopped_by = ?, stopped_at = ? WHERE id = ?")->execute([mb_substr($by, 0, 160), Engage::stamp(), $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'campaign.cancel', (string) $id, $c['name'] . ' · ' . $n . ' messages stopped, ' . $c['sent'] . ' sends before', null, $by);
        return ['ok' => true, 'campaign' => self::get($id)];
    }
}
