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
 *   SERIES    weekly, monthly, every two months, quarterly → one repeating event each
 *             (SiteEvents, like a Google Calendar series). The calendar, the weekly list and
 *             the .ics feed work out every date; nobody copies them forward.
 *   MEETINGS  the seven Expressions' weekly online meetings, for members. The plan names the
 *             day; where two share a day they get separate times, as it asks.
 *
 * Not here, because Africa GATES already publishes them with dates and its feed is on the same
 * calendar: the Alimosho Business & Innovation Summit (27 March 2027, with the Toni Awards) and
 * the Alimosho Carol Concert & Awards (18 December 2027). Adding them again would show them twice.
 *
 * Times on series and meetings are defaults for staff to change in the Studio: changing the
 * one event moves every date. seed() runs once from migration 0045 and again safely: an item
 * already there (by title and first date) is left as staff have it.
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
        ['2027-01-04', '2027-03-31', 'Volunteer Recruitment and Public Orientation 2027', 'org',
            'Afrovanguard takes on new volunteers for the year and introduces them, and the public, to how we work.', false],
        ['2027-01-04', '2027-03-31', 'NGG Club Enrolment 2027', 'sts',
            'Children join the Next Generation Genius Club for the year: weekly learning, character and talent development.', false],
        ['2027-01-04', '2027-03-31', 'School and Community Partnership Outreach 2027', 'org',
            'We visit schools and community groups to plan the year’s work with them.', false],
        ['2027-04-01', '2027-06-30', 'LCASP School Storm 2027', 'sts',
            'Street to Stardom (LCASP) visits schools across Alimosho, Isolo and Agege: character, careers and talent.', false],
        ['2027-04-01', '2027-06-30', 'Training the Trainers 2027', 'sts',
            'Instructors and mentors are prepared for the summer: how to teach, mentor and model the values.', false],
        ['2027-04-01', '2027-06-30', 'Career Awareness and Talent Discovery 2027', 'career-hub',
            'Young people meet professionals, explore careers and find the talents worth developing.', false],
        ['2027-04-01', '2027-07-31', 'Summer Impact School Registration 2027', 'sts',
            'Registration for the 2027 Summer Impact School is open.', false],
        ['2027-08-02', '2027-08-27', 'Summer Impact School 2027', 'sts',
            'Four weeks of structured learning, character development and talent discovery for children.', false],
        ['2027-07-01', '2027-09-30', 'Leadership and Talent Development Boot Camp 2027', 'sts',
            'An intensive camp in leadership, responsibility and talent for young people.', false],
        ['2027-09-01', '2027-09-30', 'Back to School and Academic Excellence Campaign 2027', 'sts',
            'Support for children going back to school, and recognition for academic excellence.', true],
        ['2027-09-01', '2027-12-31', 'Community Service and Cultural Advancement Campaigns 2027', 'kap',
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

    /** [first date, start time, end time, title, repeat preset, audience, category, venue, what it is] */
    public const SERIES = [
        ['2027-01-09', '10:00', '12:00', 'NGG Club', 'weekly', 'public', 'Learning', 'CACENTRE',
            'The Next Generation Genius Club meets every week: learning, character and talent for children.'],
        ['2027-01-09', '16:00', '17:30', 'Circle of Influence', 'weekly', 'members', 'Leadership', '',
            'Members meet each week to grow in leadership and influence, and to plan their service.'],
        ['2027-01-02', '10:00', '12:00', 'Volunteer Orientation', 'monthly_nth', 'public', 'Leadership', '',
            'New and interested volunteers learn what Afrovanguard does and how to serve. First Saturday of the month.'],
        ['2027-01-29', '18:00', '21:00', 'Community Movie Night', 'monthly_last', 'public', 'Community', '',
            'A film and conversation for the community, on the last Friday of the month.'],
        ['2027-01-31', '16:00', '18:00', 'Members’ Birthday Celebration', 'monthly_last', 'members', 'Community', '',
            'We celebrate the members whose birthdays fall in the month, on its last Sunday.'],
        ['2027-02-13', '11:00', '13:00', 'Community Advancement Forum', 'bimonthly', 'public', 'Community', '',
            'Every two months: community leaders, residents and partners meet to agree what Alimosho needs next.'],
        ['2027-03-20', '10:00', '13:00', 'Leadership Development Workshop', 'quarterly', 'members', 'Leadership', '',
            'Every quarter: a workshop on leading with integrity, accountability and responsibility.'],
        ['2027-01-30', '11:00', '15:00', 'CACENTRE Exhibition and Recognition Ceremony', 'quarterly', 'public', 'Learning', 'CACENTRE',
            'Every quarter, children exhibit their work at CACENTRE and we recognise progress and character.'],
    ];

    /**
     * The Expressions' weekly online meetings: [first date, start, end, Expression, its central
     * responsibility (The Seven Expressions, section 3), category].
     */
    public const MEETINGS = [
        ['2027-01-05', '19:00', '20:00', 'STS (Street to Stardom)', 'Preserve values and raise an incorruptible generation.', 'Learning'],
        ['2027-01-06', '19:00', '20:00', 'BEC (Business Executive Club)', 'Develop entrepreneurship as stewardship, accountable prosperity and succession.', 'Leadership'],
        ['2027-01-07', '18:00', '19:00', 'Techome', 'Protect values and advance independent community technology infrastructure.', 'Learning'],
        ['2027-01-07', '19:30', '20:30', 'Mediapro', 'Archive, document, preserve and project our narratives and values.', 'Arts'],
        ['2027-01-08', '19:00', '20:00', 'KCAP (Kingdom and Culture Advancement Project)', 'Preserve kingdoms and cultures and advance their economic value through festivals.', 'Community'],
        ['2027-01-10', '17:00', '18:00', 'Career Hub', 'Develop citizens in service, accountability and responsibility.', 'Leadership'],
        ['2027-01-10', '19:00', '20:00', 'Africa GATES', 'Project our values and culture through entertainment, talent development and community engagement.', 'Arts'],
    ];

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

        foreach (self::SERIES as [$day, $from, $to, $title, $rep, $aud, $cat, $venue, $what]) {
            if (self::hasEvent($pdo, $title, $day)) { $out['kept']++; continue; }
            self::save(['title' => $title, 'summary' => $what, 'category' => $cat, 'body' => $what,
                'starts_at' => $day . ' ' . $from, 'ends_at' => $day . ' ' . $to, 'all_day' => 0, 'venue' => $venue, 'location' => self::PLACE,
                'audience' => $aud, 'status' => 'published', 'repeat' => $rep]);
            $out['series']++;
        }

        foreach (self::MEETINGS as [$day, $from, $to, $name, $duty, $cat]) {
            $title = $name . ' weekly meeting';
            if (self::hasEvent($pdo, $title, $day)) { $out['kept']++; continue; }
            self::save(['title' => $title, 'summary' => 'The Expression’s weekly online meeting. ' . $duty, 'category' => $cat,
                'body' => $name . ' is one of Afrovanguard’s seven Expressions: a project division with its own mandate, programmes and leaders.'
                    . "\n\nIts central responsibility: " . $duty
                    . "\n\nEvery week the team reviews its projects and agrees what comes next. Minutes and action points go to Afrovanguard after each meeting.",
                'starts_at' => $day . ' ' . $from, 'ends_at' => $day . ' ' . $to, 'all_day' => 0, 'venue' => 'Online', 'location' => '',
                'audience' => 'members', 'status' => 'published', 'repeat' => 'weekly']);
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
