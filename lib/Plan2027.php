<?php
/**
 * lib/Plan2027.php — the 2027 public plan on the calendar (ADR 0083).
 *
 * From "Afrovanguard — 2027 Public Events & Activities" and "The Seven Expressions" (2027).
 * Each item goes where it belongs, so nothing on the calendar claims more than the plan says:
 *
 *   DAYS      a named day ("27 February") → a one-off event, all day, marked "proposed
 *             date". The plan gives no times, so none are made up.
 *   PROJECTS  a span or a month only ("2–27 August", "December") → a project with those
 *             dates, announced on the calendar. A month-only item covers the month and says
 *             the day will be announced. It is never pinned to an invented day.
 *             (SiteEvents, like a Google Calendar series). The calendar, the weekly list and
 *             the .ics feed work out every date; nobody copies them forward.
 *   MEETINGS  the seven Expressions' weekly online meetings, for members, on the day the
 *             document gives. It gives no time, so they are all-day: each team shares its time
 *             and link with its members.
 *
 * Not here, because Africa GATES already publishes them with dates and its feed is on the same
 * calendar: the Alimosho Business & Innovation Summit (27 March 2027, with the Toni Awards) and
 * the Alimosho Carol Concert & Awards (18 December 2027). Adding them again would show them twice.
 *
 * Left out because the plan says only how often, not which day (owner, 2026-12-19: "remove the
 * things that should not be there or may cause confusion"): the weekly NGG Club and Circle of
 * Influence, the monthly movie nights, birthdays and volunteer orientation, the Community
 * Advancement Forum every two months, and the quarterly workshops and exhibitions. Staff add
 * each as a repeating event in the Studio once its day and time are decided. correct()
 * (migration 0050) takes off the ones the first seed put on with days and times it guessed.
 *
 * seed() runs from migration 0045 and again safely: an item already there (by title and first
 * date) is left as staff have it.
 */
declare(strict_types=1);

final class Plan2027
{
    public const ACTOR = 'system:plan-2027';
    private const PLACE = 'Alimosho, Lagos';
    private const PROPOSED = 'Proposed date, to be confirmed.';

    /** [date, title, category, session, what it is] */
    public const DAYS = [
        ['2027-02-27', 'Family and CACENTRE Showcase', 'Community', 'Toni',
            'Families and the community see what children made and learnt at CACENTRE this session.'],
        ['2027-06-12', 'Community and Lifestyle Festival and Medi Awards', 'Community', 'Medi',
            'A day of culture, food, wellbeing and play for the whole community, with the Medi session’s awards.'],
        ['2027-06-19', 'CACENTRE Open House', 'Learning', 'Medi',
            'Visit CACENTRE, meet the instructors and mentors, and see how the learning works before the summer.'],
        ['2027-08-28', 'Summer Exhibition, Principal Awards and Incorruptible Child Awards', 'Learning', 'Summer',
            'The Summer Impact School closes with an exhibition of the children’s work and awards for principals and for character.'],
    ];

    /** [from, to, title, initiative slug, what it is, month only?] */
    public const PROJECTS = [
        ['2027-01-11', '2027-04-04', 'Volunteer Recruitment and Public Orientation 2027', 'org',
            'Afrovanguard takes on new volunteers for the year and introduces them, and the public, to how we work.', false],
        ['2027-01-11', '2027-04-04', 'NGG Club Enrolment 2027', 'sts',
            'Children join the Next Generation Genius Club for the year: weekly learning, character and talent development.', false],
        ['2027-01-11', '2027-04-04', 'School and Community Partnership Outreach 2027', 'org',
            'We visit schools and community groups to plan the year’s work with them.', false],
        ['2027-04-19', '2027-07-11', 'LCASP School Storm 2027', 'sts',
            'Street to Stardom (LCASP) visits schools across Alimosho, Isolo and Agege: character, careers and talent.', false],
        ['2027-04-19', '2027-07-11', 'Training the Trainers 2027', 'sts',
            'Instructors and mentors are prepared for the summer: how to teach, mentor and model the values.', false],
        ['2027-04-19', '2027-07-11', 'Career Awareness and Talent Discovery 2027', 'career-hub',
            'Young people meet professionals, explore careers and find the talents worth developing.', false],
        ['2027-04-19', '2027-07-11', 'Summer Impact School Registration 2027', 'sts',
            'Registration for the 2027 Summer Impact School is open.', false],
        ['2027-08-02', '2027-08-27', 'Summer Impact School 2027', 'sts',
            'Four weeks of structured learning, character development and talent discovery for children.', false],
        ['2027-07-19', '2027-09-12', 'Leadership and Talent Development Boot Camp 2027', 'sts',
            'An intensive camp in leadership, responsibility and talent for young people.', false],
        ['2027-07-19', '2027-09-12', 'Back to School and Academic Excellence Campaign 2027', 'sts',
            'Support for children going back to school, and recognition for academic excellence.', false],
        ['2027-09-20', '2027-12-26', 'Community Service and Cultural Advancement Campaigns 2027', 'kap',
            'Community service and cultural campaigns across Alimosho through the last session of the year.', false],
        ['2027-10-01', '2027-10-31', 'Community Awards Nominations 2027', 'org',
            'Nominate the people, businesses and leaders who served the community this year.', true],
        ['2027-10-01', '2027-11-30', 'Community Voting and Awards Assessment 2027', 'org',
            'The community votes, and the nominees are assessed, ahead of the December awards.', false],
        ['2027-12-01', '2027-12-31', 'Love Exchange Outreach 2027', 'org',
            'Our December outreach: gifts, care and time with families and children who need them.', true],
        ['2027-12-01', '2027-12-31', 'Alimosho Festival and Funfair 2027', 'kap',
            'A festival and funfair that celebrates Alimosho’s cultures and brings the community together.', true],
    ];

    /**
     * The Expressions' weekly online meetings: [first date, Expression, its central
     * responsibility (The Seven Expressions, section 3), category].
     */
    public const MEETINGS = [
        ['2027-01-05', 'STS (Street to Stardom)', 'Preserve values and raise an incorruptible generation.', 'Learning'],
        ['2027-01-06', 'BEC (Business Executive Club)', 'Develop entrepreneurship as stewardship, accountable prosperity and succession.', 'Leadership'],
        ['2027-01-07', 'Techome', 'Protect values and advance independent community technology infrastructure.', 'Learning'],
        ['2027-01-07', 'Mediapro', 'Archive, document, preserve and project our narratives and values.', 'Arts'],
        ['2027-01-08', 'KCAP (Kingdom and Culture Advancement Project)', 'Preserve kingdoms and cultures and advance their economic value through festivals.', 'Community'],
        ['2027-01-10', 'Career Hub', 'Develop citizens in service, accountability and responsibility.', 'Leadership'],
        ['2027-01-10', 'Africa GATES', 'Project our values and culture through entertainment, talent development and community engagement.', 'Arts'],
    ];

    /** Which meeting is whose: an Expression page's slug → its row in MEETINGS. */
    private const MEETING_OF = ['sts' => 0, 'bec' => 1, 'techhome' => 2, 'mediapro' => 3, 'kap' => 4, 'career-hub' => 5, 'africa-gates' => 6];

    /**
     * An Expression's weekly meeting as its page states it, read from the calendar so a time
     * staff change in the Studio shows here too: ['when' => 'Every week on Tue, 7:00pm, online',
     * 'url' => '/events/…/']. null when it is not on the calendar (deleted, draft or cancelled).
     */
    public static function meetingFor(string $slug): ?array
    {
        if (!isset(self::MEETING_OF[$slug])) return null;
        $m = self::MEETINGS[self::MEETING_OF[$slug]];
        try {
            SiteEvents::ensure();
            $st = Database::pdo()->prepare("SELECT id FROM av_site_events WHERE title = ? AND status = 'published' ORDER BY id LIMIT 1");
            $st->execute([$m[1] . ' weekly meeting']);
            $id = (int) $st->fetchColumn();
        } catch (Throwable $e) { return null; }
        $ev = $id > 0 ? SiteEvents::find($id) : null;
        if (!$ev || SiteEvents::rule($ev) === null) return null;
        $e = SiteEvents::shape($ev);
        $time = $e['time'] !== '' ? ', ' . (new DateTimeImmutable('2000-01-01 ' . $e['time']))->format('g:ia') : '';
        return ['when' => $e['repeats'] . $time . ($ev['venue'] === 'Online' ? ', online' : ''), 'url' => $e['url']];
    }

    /**
     * Members-only stretches the owner set, [first day, last day, title, category, what it is].
     * The Shutdown Retreat (owner, 2026-12-26: "on the 7 week of the session, thur, fri, sat"):
     * week 7 of the Toni session, which starts Monday 11 January (SESSIONS), is 22–28 February,
     * so Thursday 25 to Saturday 27 February.
     */
    public const MEMBER_DAYS = [
        ['2027-02-25', '2027-02-27', 'Afrovanguard 3-day Shutdown Retreat', 'Leadership',
            'Three days away, Thursday to Saturday, in week 7 of the Toni session: Afrovanguard steps back from its routine to rest, reflect and plan together.'],
    ];

    /** Add MEMBER_DAYS to the calendar for signed-in members; one already there (by title and first day) is left as staff have it. */
    public static function seedMemberDays(PDO $pdo): int
    {
        SiteEvents::ensure();
        $n = 0;
        foreach (self::MEMBER_DAYS as [$from, $to, $title, $cat, $what]) {
            if (self::hasEvent($pdo, $title, $from)) continue;
            self::save(['title' => $title, 'summary' => $what, 'category' => $cat,
                'body' => $what . "\n\nThe venue and what to bring will be shared here.",
                'starts_at' => $from, 'ends_at' => $to, 'all_day' => 1, 'location' => self::PLACE, 'audience' => 'members', 'status' => 'published']);
            $n++;
        }
        return $n;
    }

    /** Put the plan on the calendar. @return array{events:int, series:int, projects:int, kept:int} */
    public static function seed(PDO $pdo): array
    {
        SiteEvents::ensure();
        $out = ['events' => 0, 'series' => 0, 'projects' => 0, 'kept' => 0];

        foreach (self::DAYS as [$day, $title, $cat, $session, $what]) {
            if (self::hasEvent($pdo, $title, $day)) { $out['kept']++; continue; }
            self::save(['title' => $title, 'summary' => $what . ' ' . self::PROPOSED, 'category' => $cat,
                'body' => $what . "\n\nPart of the " . $session . ' session of 2027. ' . self::PROPOSED . ' The time and venue will be announced here.',
                'starts_at' => $day, 'all_day' => 1, 'location' => self::PLACE, 'audience' => 'public', 'status' => 'published']);
            $out['events']++;
        }

        foreach (self::MEETINGS as [$day, $name, $duty, $cat]) {
            $title = $name . ' weekly meeting';
            if (self::hasEvent($pdo, $title, $day)) { $out['kept']++; continue; }
            self::save(self::meeting($day, $name, $duty, $cat));
            $out['series']++;
        }

        if (class_exists('WorkProjects') && class_exists('ProjectCalendar')) {
            WorkProjects::ensure();
            ProjectCalendar::ensure();
            $have = [];
            foreach ($pdo->query('SELECT id, title FROM work_projects')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $have[self::key((string) $r['title'])] = (int) $r['id'];
            foreach (self::PROJECTS as [$from, $to, $title, $slug, $what, $monthOnly]) {
                if (isset($have[self::key($title)])) { $out['kept']++; continue; }
                $summary = $what . ($monthOnly ? ' ' . (new DateTimeImmutable($from))->format('F Y') . ': the day will be announced here.' : '');
                $now = gmdate('Y-m-d H:i:s');
                $pdo->prepare('INSERT INTO work_projects (title, summary, parent_id, status, starts_on, ends_on, location, kind, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$title, $summary, self::parent($slug), 'active', $from, $to, self::PLACE, 'general', 0, $now, $now]);
                $id = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO work_project_calendar (project_id, shown_by, shown_at) VALUES (?,?,?)')->execute([$id, self::ACTOR, $now]);
                WorkProjects::audit('project_create_plan', $id, 'Added "' . $title . '" from the 2027 public plan and announced its dates on the calendar', 0);
                $have[self::key($title)] = $id;
                $out['projects']++;
            }
        }
        return $out;
    }

    /** One Expression's weekly meeting, as the Studio would save it: all day, every week. */
    private static function meeting(string $day, string $name, string $duty, string $cat): array
    {
        return ['title' => $name . ' weekly meeting', 'summary' => 'The Expression’s weekly online meeting. ' . $duty, 'category' => $cat,
            'body' => $name . ' is one of Afrovanguard’s seven Expressions: a project division with its own mandate, programmes and leaders.'
                . "\n\nIts central responsibility: " . $duty
                . "\n\nEvery week the team reviews its projects and agrees what comes next. The team shares the time and the link with its members.",
            'starts_at' => $day, 'ends_at' => '', 'all_day' => 1, 'venue' => 'Online', 'location' => '',
            'audience' => 'members', 'status' => 'published', 'repeat' => 'weekly'];
    }

    /**
     * The plan's regular activities, as it gives them: how often, never a day it does not name.
     * The calendar page lists them beside every month from January 2027 ("Regular activities"),
     * so they are on the calendar without a guessed date. When staff set a day, they add it in the
     * Studio as a repeating event and it shows on the grid too. [how often, what, link]
     */
    public const REGULAR = [
        ['Every week', 'NGG Club activities', '/projects/sts/'],
        ['Every week', 'Circle of Influence activities', ''],
        ['Every month', 'Community movie night', ''],
        ['Every month', 'Birthday celebrations', ''],
        ['Every month', 'Volunteer orientation', ''],
        ['Every two months', 'Community Advancement Forum', ''],
        ['Every quarter', 'Leadership development workshop', ''],
        ['Every quarter', 'CACENTRE exhibition', ''],
        ['Every quarter', 'Recognition ceremony', ''],
        ['Every year', 'Afrovanguard Public Impact Report', '/reports/impact/'],
    ];

    /** The regular activities for a month ('YYYY-MM'): the plan's, from January 2027. */
    public static function regularFor(string $ym): array
    {
        return $ym >= '2027-01' ? self::REGULAR : [];
    }

    /** What the first seed put on with a day or time the plan does not give. */
    public const GUESSED = ['NGG Club', 'Circle of Influence', 'Volunteer Orientation', 'Community Movie Night', 'Members’ Birthday Celebration',
        'Community Advancement Forum', 'Leadership Development Workshop', 'CACENTRE Exhibition and Recognition Ceremony'];

    /**
     * The 2027 programme sessions as CACENTRE publishes them (its ProgrammeSessions::PUBLISHED,
     * 2026-12-18). A project that runs through a session runs exactly over it (owner, 2026-12-19);
     * a project the plan names a month or days for keeps those.
     */
    public const SESSIONS = [
        'Toni' => ['2027-01-11', '2027-04-04'],
        'Medi' => ['2027-04-19', '2027-07-11'],
        'Summer' => ['2027-07-19', '2027-09-12'],
        'Domi' => ['2027-09-20', '2027-12-26'],
    ];

    /** Dates an earlier seed gave a project, still there if staff never changed them: title => [[from, to], …]. */
    private const OLD_SPANS = [
        'Volunteer Recruitment and Public Orientation 2027' => [['2027-01-04', '2027-03-31'], ['2027-01-01', '2027-03-31']],
        'NGG Club Enrolment 2027' => [['2027-01-04', '2027-03-31'], ['2027-01-01', '2027-03-31']],
        'School and Community Partnership Outreach 2027' => [['2027-01-04', '2027-03-31'], ['2027-01-01', '2027-03-31']],
        'LCASP School Storm 2027' => [['2027-04-01', '2027-06-30']],
        'Training the Trainers 2027' => [['2027-04-01', '2027-06-30']],
        'Career Awareness and Talent Discovery 2027' => [['2027-04-01', '2027-06-30']],
        'Summer Impact School Registration 2027' => [['2027-04-01', '2027-07-31'], ['2027-04-01', '2027-06-30']],
        'Leadership and Talent Development Boot Camp 2027' => [['2027-07-01', '2027-09-30']],
        'Back to School and Academic Excellence Campaign 2027' => [['2027-09-01', '2027-09-30'], ['2027-07-01', '2027-09-30']],
        'Community Service and Cultural Advancement Campaigns 2027' => [['2027-09-01', '2027-12-31']],
    ];

    /**
     * Take off what the first seed guessed (migration 0050). Only what is still exactly as the
     * seed left it: an event or project staff have edited stays as they have it.
     * @return array{removed:int, meetings:int, projects:int}
     */
    public static function correct(PDO $pdo): array
    {
        SiteEvents::ensure();
        $out = ['removed' => 0, 'meetings' => 0, 'projects' => 0];
        $untouched = static function (string $title) use ($pdo): array {
            $st = $pdo->prepare('SELECT id FROM av_site_events WHERE title = ? AND created_by = ? AND updated_at = created_at');
            $st->execute([$title, self::ACTOR]);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        };
        foreach (self::GUESSED as $title) foreach ($untouched($title) as $id) {
            if (!empty(SiteEvents::delete($id, self::ACTOR)['ok'])) $out['removed']++;
        }
        foreach (self::MEETINGS as [$day, $name, $duty, $cat]) foreach ($untouched($name . ' weekly meeting') as $id) {
            $ev = SiteEvents::find($id);
            if (!$ev || $ev['all_day'] === 1) continue;
            $r = SiteEvents::save(['id' => $id] + self::meeting($day, $name, $duty, $cat), self::ACTOR);
            if (!empty($r['ok'])) $out['meetings']++;
        }
        if (class_exists('WorkProjects')) {
            $want = [];
            foreach (self::PROJECTS as [$from, $to, $title, $slug, $what, $monthOnly]) $want[$title] = [$from, $to, $what, $monthOnly];
            foreach (self::OLD_SPANS as $title => $spans) foreach ($spans as [$of, $ot]) {
                [$from, $to, $what] = $want[$title];
                $st = $pdo->prepare('SELECT id FROM work_projects WHERE title = ? AND starts_on = ? AND ends_on = ? AND created_by = 0');
                $st->execute([$title, $of, $ot]);
                foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $id) {
                    $pdo->prepare("UPDATE work_projects SET starts_on = ?, ends_on = ?, summary = CASE WHEN summary LIKE '%the day will be announced here.' THEN ? ELSE summary END, updated_at = ? WHERE id = ?")
                        ->execute([$from, $to, $what, gmdate('Y-m-d H:i:s'), $id]);
                    WorkProjects::audit('project_fix_plan', $id, 'Dates set to the 2027 session: ' . $from . ' to ' . $to, 0);
                    $out['projects']++;
                }
            }
        }
        return $out;
    }

    private static function save(array $in): void
    {
        $r = SiteEvents::save($in, self::ACTOR);
        if (empty($r['ok'])) throw new RuntimeException('Plan2027: ' . $in['title'] . ': ' . ($r['error'] ?? 'not saved'));
    }

    private static function hasEvent(PDO $pdo, string $title, string $day): bool
    {
        $st = $pdo->prepare('SELECT 1 FROM av_site_events WHERE title = ? AND substr(starts_at, 1, 10) = ? LIMIT 1');
        $st->execute([$title, $day]);
        return (bool) $st->fetchColumn();
    }

    private static function key(string $t): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($t)));
    }

    private static function parent(string $slug): int
    {
        if ($slug === 'org' || !class_exists('VolunteerProjects')) return 0;
        return (int) ((VolunteerProjects::bySlug($slug) ?? [])['id'] ?? 0);
    }
}
