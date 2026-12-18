<?php
/**
 * lib/EventsCalendar.php — everything on the calendar page (/events/calendar/), not just events.
 *
 * SiteEvents::month() is the events: ours, Africa GATES' and the summit. On top of it
 * this lays, per ADR 0072:
 *
 *   programme   the year's sessions (Toni, Medi, Summer, Domi), read from CACENTRE
 *               through ProgrammeSessions. Shown as a band across each week a session
 *               covers ("Toni 2027 · week 3 of 12"), with its first and last day in the
 *               agenda. Everyone sees them.
 *   anniversary Afrovanguard's anniversary, 9 November (AV_FOUNDING_MD). Of the holidays
 *               the site celebrates, the owner wanted only this one on the calendar.
 *   mine        signed in: the member's own schedule, from TeamCalendar::feed (mentorship
 *               and circle sessions, meetings, tasks due, reminders, the team's own events).
 *               Nobody else ever sees them.
 *   birthday    signed in: the member's own; other members' only as each chose in "who
 *               sees my birthday" (MemberDetails::BIRTHDAY_SHOW: the whole community, or
 *               the team); the Team directory's only to the team. Never to a visitor.
 *
 * Each item has the same shape as an event's day item, so the page draws them alike.
 */
declare(strict_types=1);

require_once __DIR__ . '/celebrations.php';   /* AV_FOUNDING_MD, AV_FOUNDED_YEAR */
require_once __DIR__ . '/TeamCalendar.php';   /* the member's own schedule */
require_once __DIR__ . '/Reminders.php';      /* …its reminders (as portal/calendar.php loads them) */

final class EventsCalendar
{
    /** TeamCalendar kinds that are already on the calendar as events. */
    private const EVENT_KINDS = ['site', 'afg'];
    /** How each kind of the member's own item is named, and where it opens. */
    private const MINE = [
        'session'  => ['Mentorship', '/portal/#mentorship'],
        'meeting'  => ['Meeting', '/portal/#tools'],
        'task'     => ['Task due', '/portal/#tasks'],
        'reminder' => ['Reminder', '/portal/#tools'],
        'event'    => ['Team', '/portal/#tools'],
        'gcal'     => ['Team calendar', '/portal/#tools'],
    ];

    /** The month, with every layer this viewer may see. Same shape as SiteEvents::month(), plus bands and sessions. */
    public static function month(?array $u, string $ym, ?int $now = null): array
    {
        $m = SiteEvents::month($u, $ym, $now);
        $cells = array_merge(...$m['weeks']);
        $from = $cells[0]['date']; $to = $cells[count($cells) - 1]['date'];
        $extra = [];
        $put = static function (string $date, array $it) use (&$extra, $from, $to): void {
            if ($date < $from || $date > $to) return;
            $extra[$date][] = $it + [
                'url' => '', 'external' => false, 'time' => '', 'end_time' => '', 'all_day' => true, 'continues' => false,
                'location' => '', 'audience' => 'public', 'cancelled' => false, 'host' => '', 'starts' => $date, 'ends' => $date, 'tag' => '', 'note' => '',
            ];
        };

        /* The anniversary. */
        $md = defined('AV_FOUNDING_MD') ? AV_FOUNDING_MD : '11-09';
        $founded = defined('AV_FOUNDED_YEAR') ? (int) AV_FOUNDED_YEAR : 2017;
        foreach (array_unique([(int) substr($from, 0, 4), (int) substr($to, 0, 4)]) as $y) {
            $n = $y - $founded;
            if ($n > 0) $put("$y-$md", ['title' => 'Afrovanguard Anniversary', 'source' => 'anniversary', 'url' => '/about.html',
                'note' => $n . ($n === 1 ? ' year' : ' years') . ' since ' . $founded, 'host' => 'Afrovanguard']);
        }

        /* Programme sessions: bands across the weeks, and the first and last day in the agenda. */
        $sessions = self::sessions($from, $to, $now);
        $bands = array_fill(0, count($m['weeks']), []);
        foreach ($sessions as $s) {
            $name = $s['title'];
            $put($s['start_date'], ['title' => $name . ' begins', 'source' => 'programme', 'tag' => 'Programme',
                'note' => $s['total_weeks'] . ' weeks, to ' . self::d($s['end_date']) . ($s['theme'] !== '' ? ' · ' . $s['theme'] : ''),
                'starts' => $s['start_date'], 'ends' => $s['end_date']]);
            $put($s['end_date'], ['title' => $name . ' ends', 'source' => 'programme', 'tag' => 'Programme',
                'note' => 'Last day of ' . $s['total_weeks'] . ' weeks', 'starts' => $s['start_date'], 'ends' => $s['end_date']]);
            foreach ($m['weeks'] as $w => $week) {
                $cols = [];
                foreach ($week as $c => $day) if ($day['date'] >= $s['start_date'] && $day['date'] <= $s['end_date']) $cols[] = $c;
                if (!$cols) continue;
                $first = $week[$cols[0]]['date'];
                $bands[$w][] = [
                    'title' => $name, 'theme' => $s['theme'], 'from' => $cols[0], 'to' => end($cols),
                    'week' => intdiv(self::days($s['start_date'], $first), 7) + 1, 'of' => $s['total_weeks'],
                    'starts' => $first === $s['start_date'], 'ends' => $week[end($cols)]['date'] === $s['end_date'],
                ];
            }
        }

        if ($u) {
            foreach (self::mine($u, $from, $to) as [$date, $it]) $put($date, $it);
            foreach (self::birthdays($u, $from, $to) as [$date, $it]) $put($date, $it);
        }

        foreach ($cells as &$c) {
            if (empty($extra[$c['date']])) continue;
            $c['events'] = array_merge($c['events'], $extra[$c['date']]);
            usort($c['events'], static fn($a, $b) => [$a['time'] !== '', $a['time'], self::rank($a), $a['title']] <=> [$b['time'] !== '', $b['time'], self::rank($b), $b['title']]);
        }
        unset($c);
        $m['weeks'] = array_chunk($cells, 7);
        $m['bands'] = $bands;
        $m['sessions'] = array_values(array_filter($sessions, static fn($s) => $s['start_date'] <= $m['ym'] . '-31' && $s['end_date'] >= $m['ym'] . '-01'));
        $m['signed_in'] = (bool) $u;
        return $m;
    }

    /** All-day items in a steady order: anniversary, programme, birthdays, then the rest. */
    private static function rank(array $x): int
    {
        return ['anniversary' => 0, 'programme' => 1, 'birthday' => 2][$x['source']] ?? 3;
    }

    /** The programme sessions that touch [$from, $to], named as people say them ("Toni 2027"). */
    public static function sessions(string $from, string $to, ?int $now = null): array
    {
        if (!class_exists('ProgrammeSessions')) return [];
        $out = [];
        try {
            foreach (array_unique([(int) substr($from, 0, 4), (int) substr($to, 0, 4)]) as $y) {
                foreach (ProgrammeSessions::forYear($y, $now) as $s) {
                    $sd = (string) ($s['start_date'] ?? ''); $ed = (string) ($s['end_date'] ?? '');
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ed) || $ed < $sd) continue;
                    if ($sd > $to || $ed < $from) continue;
                    $name = trim((string) ($s['name'] ?? $s['code'] ?? ''));
                    if ($name === strtoupper($name)) $name = ucfirst(strtolower($name));
                    $out[(string) $s['session_id']] = [
                        'id' => (string) $s['session_id'], 'title' => $name . ' ' . (int) $s['year'],
                        'start_date' => $sd, 'end_date' => $ed, 'theme' => trim((string) ($s['theme'] ?? '')),
                        'total_weeks' => (int) ($s['total_weeks'] ?? 0) ?: (int) ceil((self::days($sd, $ed) + 1) / 7),
                    ];
                }
            }
        } catch (Throwable $e) { error_log('[calendar] programme sessions: ' . $e->getMessage()); }
        usort($out, static fn($a, $b) => $a['start_date'] <=> $b['start_date']);
        return $out;
    }

    /** The member's own schedule, as [date, item] pairs. */
    private static function mine(array $u, string $from, string $to): array
    {
        if (!class_exists('TeamCalendar')) return [];
        $uid = (int) ($u['id'] ?? 0);
        if ($uid <= 0) return [];
        $out = [];
        try {
            foreach (TeamCalendar::feed($uid, $from, $to, LmsAuth::isOrgMember($u)) as $it) {
                $kind = (string) ($it['kind'] ?? '');
                if (in_array($kind, self::EVENT_KINDS, true) || !isset(self::MINE[$kind])) continue;
                [$tag, $where] = self::MINE[$kind];
                $date = (string) $it['date']; $time = (string) ($it['time'] ?? '');
                /* Meetings are kept in UTC; the calendar is Lagos time. */
                if ($kind === 'meeting' && (int) ($it['id'] ?? 0) > 0 && $time !== '') {
                    $l = (new DateTimeImmutable("$date $time", new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Lagos'));
                    $date = $l->format('Y-m-d'); $time = $l->format('H:i');
                }
                $link = (string) ($it['url'] ?? '');
                $out[] = [$date, [
                    'title' => (string) $it['title'], 'source' => 'mine', 'tag' => $tag, 'audience' => 'mine',
                    'url' => preg_match('~^https://~i', $link) ? $link : $where, 'external' => (bool) preg_match('~^https://~i', $link),
                    'time' => $time, 'all_day' => $time === '', 'location' => (string) ($it['location'] ?? ''),
                    'note' => (string) ($it['note'] ?? ''), 'cancelled' => false, 'done' => !empty($it['done']),
                ]];
            }
        } catch (Throwable $e) { error_log('[calendar] own schedule: ' . $e->getMessage()); }
        return $out;
    }

    /**
     * Birthdays this viewer may see, as [date, item] pairs: their own; members who
     * share theirs with the whole community, or with the team when the viewer is on it;
     * and, for the team, the Team directory's. A name is first name and initial.
     */
    public static function birthdays(array $u, string $from, string $to): array
    {
        $uid = (int) ($u['id'] ?? 0);
        $org = LmsAuth::isOrgMember($u);
        $days = [];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $key = $d->format('Y-m-d');
            $days[substr($key, 5)][] = $key;
            /* 29 February is kept on the 28th in other years (Birthdays::matches). */
            if (substr($key, 5) === '02-28' && !checkdate(2, 29, (int) substr($key, 0, 4))) $days['02-29'][] = $key;
        }
        $out = []; $seen = [];
        $add = static function (string $md, string $title, string $email) use (&$out, &$seen, $days): void {
            $email = strtolower(trim($email));
            if ($email !== '' && isset($seen[$email])) return;
            if ($email !== '') $seen[$email] = true;
            foreach ($days[$md] ?? [] as $date) $out[] = [$date, ['title' => $title, 'source' => 'birthday', 'tag' => 'Birthday', 'audience' => 'members']];
        };
        try {
            Birthdays::ensure();
            if (class_exists('MemberDetails')) MemberDetails::ensure();
            $show = $org ? ['community', 'team'] : ['community'];
            $in = implode(',', array_fill(0, count($show), '?'));
            $st = Database::pdo()->prepare("SELECT u.id, u.name, u.email, u.birthday FROM lms_users u LEFT JOIN member_details d ON d.user_id = u.id
                                            WHERE u.status = 'active' AND u.birthday <> '' AND (u.id = ? OR d.birthday_show IN ($in)) ORDER BY u.id = ? DESC, u.name");
            $st->execute(array_merge([$uid], $show, [$uid]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $title = (int) $r['id'] === $uid ? 'Your birthday' : self::shortName((string) $r['name']) . '’s birthday';
                $add((string) $r['birthday'], $title, (string) $r['email']);
            }
        } catch (Throwable $e) { error_log('[calendar] member birthdays: ' . $e->getMessage()); }
        if ($org) {
            try {
                if (function_exists('av_team_ensure')) av_team_ensure(Database::pdo());
                foreach (Database::pdo()->query("SELECT name, email, birthday FROM team WHERE active = 1 AND birthday <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    if (preg_match('/^\d{2}-\d{2}$/', (string) $r['birthday'])) $add((string) $r['birthday'], self::shortName((string) $r['name']) . '’s birthday', (string) $r['email']);
                }
            } catch (Throwable $e) { error_log('[calendar] team birthdays: ' . $e->getMessage()); }
        }
        return $out;
    }

    /** "Adaeze Okafor" → "Adaeze O." */
    public static function shortName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        if (!$parts || $parts[0] === '') return 'A member';
        return $parts[0] . (isset($parts[1]) ? ' ' . mb_substr($parts[count($parts) - 1], 0, 1) . '.' : '');
    }

    private static function days(string $a, string $b): int
    {
        return (int) (new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->format('%r%a');
    }

    private static function d(string $ymd): string
    {
        return (new DateTimeImmutable($ymd))->format('j M');
    }
}
