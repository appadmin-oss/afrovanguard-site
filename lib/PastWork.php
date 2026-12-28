<?php
/**
 * lib/PastWork.php — the work Afrovanguard did from 2017 to 2025, put on the system once
 * (owner, 2026-12-19; ADR 0080).
 *
 * ── WHERE IT COMES FROM ────────────────────────────────────────────────────
 * The organisation's "2017 - 2025 Annual Report" (Canva). The live records
 * ("2019 Refresh Alimosho" and the others) were taken from the same report. Each
 * year in the report names its projects with one result each ("Trained 150 youths
 * in media communication"); every row below is one of those, in the report's own
 * words and numbers. Nothing is added that the report does not say:
 *   · a date only where a public news report gives one (Alimosho Today: the 2022
 *     Business Summit, the 2024 Ogidi Ọmọ concert) and the schools and partners it
 *     names; otherwise the year: a record then runs 1 January to 31 December and
 *     shows as the year alone (PublicProjects::wholeYear), and its event has no date;
 *   · no money: the report's generated / spent figures are marked "Strictly
 *     Confidential" and stay off the public record;
 *   · partners named by the owner (YEAR_PARTNERS) beside the report's own;
 *   · where the report disagrees with itself (2022 Business Summit: 20 start-ups
 *     on the page, 80 in the timeline), the lower number, and the note says so.
 *
 * ── HOW IT LANDS ───────────────────────────────────────────────────────────
 * Each row becomes a completed "General" project (Afrovanguard's own work) under
 * its expression, with one event carrying the number reached, and is put in the
 * publishing queue ("Waiting for review"), NOT published: the public record says
 * it was checked by staff who are not on the project, so staff check each one
 * (Studio, Projects, Public records) and publish it there. A row already on the
 * system (the three live records among them) is not added again: its gaps are
 * filled instead (seed), so running it twice changes nothing the second time.
 *
 * Runs from migration 0040 (deploy and the cron tick), which is once.
 */
declare(strict_types=1);

final class PastWork
{
    public const PLACE = 'Alimosho, Lagos';

    /** Partners on every project of these years (owner, 2026-12-19), as well as a row's own. */
    public const YEAR_PARTNERS = [
        [2020, 2023, 'Damope Studios', 'organisation', ''],
        [2020, 2023, 'Dogman Pet World', 'organisation', ''],
    ];

    /**
     * What the first seed (migration 0040) got wrong, put right by correct() (migration 0042).
     * Three of the 2022 summit's partners came from a news search, not the Annual Report,
     * and the owner says they are wrong (Afrostrength and the two Alimosho media partners stay); "Partner organisation" said nothing the kind
     * did not. Only what the seed itself wrote is touched: a partner staff added, or a summary
     * or note staff changed, is left alone.
     */
    public const WRONG_PARTNERS = [
        2022 => ['Sterling Bank', 'Fundbox.ng', 'WeCare Foundation'],
    ];
    /** People counted at a seeded event that first had no number: [project title => count]. */
    public const COUNTS = ['2025 Alimosho Summer School' => 86, '2025 BEC employability training' => 50];

    /** Seeded counts that were wrong, corrected only while staff have not changed them: [project title => [was, now]] (owner, 2026-12-28). */
    public const FIX_COUNTS = ['2023 Alimosho School Storm' => [30000, 3000], '2024 Alimosho School Storm' => [32000, 2000]];

    public const OLD_TEXT = [
        'summary' => [
            'A summit for local businesses on 17 December 2022 at Lagos Theatre, Igando, with mentoring, grants and loans.' => 'A summit for local businesses on 17 December 2022 at Lagos Theatre, Igando.',
            /* The report's own bookkeeping, not something a reader needs. */
            ' The report puts the year\'s reach at about 966 people.' => ' About 966 people took part.',
            ' The report counts 20 start-ups on its year page and 80 in its timeline. Financial management training came from Dr Famodun of Damns Consulting.' => ' Twenty start-ups took part, with financial management training from Damns Consulting.',
            ' The report counts more than 30,000 students reached.' => ' More than 3,000 students were reached.',
            /* School Storm reached about 3,000 students in 2023 and 2,000 in 2024 (owner, 2026-12-28), not 30,000 and 32,000. */
            ' More than 30,000 students were reached.' => ' More than 3,000 students were reached.',
            'reaching more than 32,000 students.' => 'reaching more than 2,000 students.',
            /* 2025 rows, filled in from the 2025 Afrovanguard Impact Report (migration 0043). */
            'The Summer School stretched to four centres across Alimosho, with art, tech and media skills for children.' => 'The Summer School grew to four centres: Alagbado Junior Grammar School, Olorunfunmi Junior Grammar School, Alimosho Senior Grammar School and Orisumbare Senior Secondary School. 86 children trained in music, art, coding, graphics, catering and crafts, taught in part by NGG alumni and MediaPro and Techome graduates.',
            'The Ogidi Ọmọ concert, showing the talent developed through Street-To-Stardom and the Summer School.' => 'The Ogidi Ọmọ concert, “Dream Big or Die Small”, closed the 2025 Summer School: the students performed and showed what they had learnt, with a panel session.',
            'The Business Executive Club delivered BCU training alongside employability training tailored for entrepreneurs.' => 'With Scallop Media and Tech, a three-month programme of digital business skills for women entrepreneurs and employability training with internships. More than 50 entrepreneurs trained, and many found jobs.',
            'BCU training for entrepreneurs and career professionals in Google Workspace, data analysis, project management and digital marketing.' => 'The Business and Career Upgrade (BCU): five weeks of training for entrepreneurs and career professionals in Google Workspace, Excel for data analysis, project management and digital marketing.',
            'We launched the CACENTRE in Ayobo, after parents there asked for a centre, and the NGG programme resumed there after the summer break.' => 'Our 8th anniversary opened the Community Advancement Centre (CACENTRE) in Ayobo, after parents there asked for one. The Next Generation Genius Club resumed there after the summer, and donors equipped it with laptops, furniture and books.',
        ],
        'contribution' => ['Partner organisation' => '', 'Co-delivered the training' => 'Training partner; covered the full cost', 'Supported the training' => 'Training partner', 'Financial management training for start-ups, youths and teens (Dr Famodun)' => 'Financial management training for start-ups, youths and teens'],
    ];

    /**
     * [year, title, vol_projects slug, event kind, people reached (0 = not stated), summary,
     *  extras: on (the day, when known), place, partners [name, kind, what they gave]]
     * @var list<array{0:int,1:string,2:string,3:string,4:int,5:string,6?:array<string,mixed>}>
     */
    public const ROWS = [
        [2017, 'Community Award and Carol', 'afrovanguard', 'other', 966,
            'Our first community event. We recognised and awarded 40 local talents, fostering unity in the community. About 966 people took part.'],
        [2018, 'Ambassadors Training', 'afrovanguard', 'workshop', 150,
            'A leadership programme for 150 members of the community: nurturing volunteer leaders who could create a positive impact and help steer the community away from crime.'],
        [2019, 'Refresh Alimosho', 'afrovanguard', 'outreach', 200,
            'Engaged 200 youths, revitalising community involvement in Alimosho.'],
        [2019, 'Alimosho Carol Concert', 'sts', 'other', 50,
            'Trained 50 children and showcased their talents at the Alimosho Carol Concert.'],
        [2019, 'Bright Easter Concert', 'sts', 'other', 200,
            'The Bright Easter Concert celebrated Easter with 200 joyful children from the community.'],
        [2019, 'BEC 2020 start-up training', 'bec', 'workshop', 75,
            'The Business Executive Club trained 75 start-ups, boosting the local economy.'],
        [2020, 'Alimosho Business Summit', 'bec', 'other', 100,
            'After COVID-19, a business summit that empowered 100 youths with business skills, with training for start-ups and small businesses.'],
        [2020, 'Africa GATES', 'africa-gates', 'launch', 1000,
            'The Africa GATES team was inaugurated. It exhibited 50 talents and engaged 1,000 youths.'],
        [2020, 'Alimosho Celebrate Nigeria', 'afrovanguard', 'other', 170,
            'Engaged 170 youths in a celebration of culture and of Nigeria.'],
        [2021, 'Community Influencers Summit', 'afrovanguard', 'workshop', 25,
            'Empowered 25 youths in leadership, cultivating influential figures in education, media, politics and more.'],
        [2021, 'Project T3', 'techhome', 'workshop', 300,
            'A tech-skills programme: 300 young people screened and 100 trained, in the year we expanded into tech through partnerships such as Quanta Africa.'],
        [2021, 'Pre-Alimosho Festival', 'sts', 'other', 80,
            'Involved 80 artists, building excitement ahead of the Alimosho Festival.'],
        [2021, 'MediaPro 1.0', 'mediapro', 'workshop', 150,
            'The first MediaPro: 150 youths trained in media and communication.'],
        [2022, 'MediaPro 2.0', 'mediapro', 'workshop', 70,
            'Advanced media training for 70 young people, following MediaPro 1.0.'],
        [2022, 'Alimosho Celebrate Nigeria', 'afrovanguard', 'other', 200,
            'Engaged 200 youths in community activities, celebrating Nigeria.'],
        [2022, 'Alimosho Choral Awards', 'sts', 'other', 0,
            'Recognised outstanding choral talent and contributions in the community.'],
        [2022, 'Alimosho Business Summit', 'bec', 'other', 20,
            'A summit for local businesses on 17 December 2022 at Lagos Theatre, Igando. Twenty start-ups took part, with financial management training from Damns Consulting.',
            ['on' => '2022-12-17', 'place' => 'Lagos Theatre, Igando', 'partners' => [
                ['Damns Consulting', 'company', 'Financial management training for start-ups, youths and teens'],
                ['Afrostrength Ltd', 'company', 'Summit partner'],
                ['AlimoshoToday.com', 'company', 'Media partner'], ['AlimoshoTv.com', 'company', 'Media partner']]]],
        [2022, '#ResponsibilityNow campaign', 'afrovanguard', 'outreach', 0,
            'Our #ResponsibilityNow campaign: asking people in the community to take responsibility for solving its problems, without waiting for someone else.'],
        [2023, 'Alimosho Careers', 'career-hub', 'workshop', 1300,
            'Engaged 1,300 people in career activities, online and in person.'],
        [2023, 'Alimosho Online Market', 'bec', 'other', 500,
            'Supported 500 businesses online through the Alimosho Online Market.'],
        [2023, 'Alimosho Business Hangout', 'bec', 'meeting', 45,
            'The Alimosho Business Hangout brought 45 start-ups together to meet and learn from one another.'],
        [2023, 'Alimosho School Storm', 'sts', 'outreach', 3000,
            'Street-To-Stardom\'s outreach to public schools in Alimosho, encouraging students to pursue their talents. Schools visited include Community Junior Grammar School, Akowonjo, Alimosho Grammar School and Sasa Community Senior High School. More than 3,000 students were reached.',
            ['partners' => [['Community Junior Grammar School, Akowonjo', 'school', 'Hosted a School Storm visit'], ['Alimosho Grammar School', 'school', 'Hosted a School Storm visit'],
                ['Sasa Community Senior High School', 'school', 'Hosted a School Storm visit']]]],
        [2023, 'Alimosho Summer School', 'sts', 'workshop', 150,
            'The first Alimosho Summer School, at Egbeda and Ikotun: more than 150 children trained in art, tech and media skills.'],
        [2024, 'Alimosho School Storm', 'sts', 'outreach', 2000,
            'School Storm returned to ten public secondary schools in Alimosho, with the approval of the Lagos State Ministry of Education, reaching more than 2,000 students.',
            ['partners' => [['Lagos State Ministry of Education, District 1', 'government', 'Approved the outreach to its schools']]]],
        [2024, 'Alimosho Summer School', 'sts', 'workshop', 250,
            'Four weeks of art, tech and media skills at Alimosho Junior Grammar School and Ikotun Senior High School: more than 250 children trained.'],
        [2024, 'MediaPro and Techome training', 'techhome', 'workshop', 250,
            'MediaPro and Techome trained 250 youths in media and tech skills, and engaged them in career activities.'],
        [2024, 'Women Business Training', 'bec', 'workshop', 1000,
            'With the Enterprise Development Centre and Mastercard, we trained more than 1,000 women in business in the Alimosho community.',
            ['partners' => [['Enterprise Development Centre', 'organisation', 'Training partner; covered the full cost'], ['Mastercard', 'company', 'Training partner']]]],
        [2024, 'Alimosho Trade Fair', 'bec', 'other', 500,
            'A trade fair at Eduland Schools, Akowonjo, with more than 25 vendors and 500 shoppers.', ['place' => 'Eduland Schools, Akowonjo']],
        [2024, 'Alimosho Business Awards', 'bec', 'other', 0,
            'We awarded 20 entrepreneurs who are making a change in their environment and community.'],
        [2024, 'Ogidi Ọmọ Concert and Exhibition', 'sts', 'other', 0,
            'The Summer School\'s closing concert and exhibition on 7 September 2024 at Lagos Theatre, Igando: the students performed and showed their work, with a panel session and an award for the best student.',
            ['on' => '2024-09-07', 'place' => 'Lagos Theatre, Igando']],
        [2025, 'Alimosho Summer School', 'sts', 'workshop', 86,
            'The Summer School grew to four centres: Alagbado Junior Grammar School, Olorunfunmi Junior Grammar School, Alimosho Senior Grammar School and Orisumbare Senior Secondary School. 86 children trained in music, art, coding, graphics, catering and crafts, taught in part by NGG alumni and MediaPro and Techome graduates.'],
        [2025, 'Ogidi Ọmọ Concert', 'sts', 'other', 0,
            'The Ogidi Ọmọ concert, “Dream Big or Die Small”, closed the 2025 Summer School: the students performed and showed what they had learnt, with a panel session.'],
        [2025, 'Digital skills for women entrepreneurs', 'techhome', 'workshop', 0,
            'Techome trained female entrepreneurs in digital skills, including digital marketing and data analysis.'],
        [2025, 'BEC employability training', 'bec', 'workshop', 50,
            'With Scallop Media and Tech, a three-month programme of digital business skills for women entrepreneurs and employability training with internships. More than 50 entrepreneurs trained, and many found jobs.',
            ['partners' => [['Scallop Media and Tech', 'company', 'Co-delivered the training and internships']]]],
        [2025, 'Alimosho Careers BCU training', 'career-hub', 'workshop', 0,
            'The Business and Career Upgrade (BCU): five weeks of training for entrepreneurs and career professionals in Google Workspace, Excel for data analysis, project management and digital marketing.'],
        [2025, 'CACENTRE Ayobo', 'afrovanguard', 'launch', 0,
            'Our 8th anniversary opened the Community Advancement Centre (CACENTRE) in Ayobo, after parents there asked for one. The Next Generation Genius Club resumed there after the summer, and donors equipped it with laptops, furniture and books.'],
        [2025, 'Alimosho School Storm', 'sts', 'outreach', 0,
            'School Storm took the seven core values into ten public secondary schools along the Ayobo, Ijaiye, Egbeda and Idimu axis, with the approval of the Lagos State Ministry of Education, Education District 1.',
            ['partners' => [['Lagos State Ministry of Education, District 1', 'government', 'Approved the outreach to its schools']]]],
        [2025, 'MediaPro online training', 'mediapro', 'workshop', 12,
            'MediaPro moved online to reach students who missed the physical sessions: 12 trained in sound engineering, cinematography, graphic design and video editing, with a Community Advancement Masterclass before every class.'],
        [2025, 'Techome online training', 'techhome', 'workshop', 7,
            'Techome ran online alongside MediaPro: 7 students trained in cybersecurity, front-end and back-end development and data analysis, working on solutions to community problems.'],
        [2025, 'Green Root Naija', 'africa-gates', 'other', 1000,
            'Africa G.A.T.E.S. managed Green Root Naija for Simply Green Africa, a gathering on sustainable living and grassroots climate action that reached more than 1,000 people.',
            ['partners' => [['Simply Green Africa', 'organisation', 'Host of the event']]]],
        [2025, 'NextGen Vanguard programme', 'ngv', 'launch', 0,
            'We started the NextGen Vanguard programme, which recruited five new participants.'],
        [2025, 'Community Advancement Forum', 'afrovanguard', 'launch', 0,
            'We launched the Community Advancement Forum, a meeting place for community leaders, professionals, youths, parents and development partners to address local challenges.'],
        [2025, 'CIMC graduation', 'afrovanguard', 'other', 5,
            'The CIMC programme successfully graduated five trainees in 2025.'],
    ];

    /**
     * A row's partners: its own, then the partners of its year.
     * @return list<array{0:string,1:string,2:string}>
     */
    public static function partners(array $row): array
    {
        $out = $row[6]['partners'] ?? [];
        foreach (self::YEAR_PARTNERS as [$from, $to, $name, $kind, $gave]) if ($row[0] >= $from && $row[0] <= $to) $out[] = [$name, $kind, $gave];
        return $out;
    }

    /** "2021 MediaPro 1.0": the year first, as the live records have it. */
    public static function title(array $row): string { return $row[0] . ' ' . $row[1]; }

    /**
     * Put every row on the system: a new record for one that is not there, and the gaps filled
     * on one that is (matched on its year and name, in any order: "Alimosho Festival 2018" is
     * "2018 Alimosho Festival"). Filling a gap never overwrites what staff wrote: a summary is
     * set only when the record has none worth publishing, an expression only when it has none,
     * dates and a place only when empty, an event only when it has none, and a partner only
     * when not listed already. A record keeps its publishing state.
     * $rows: these rows instead of ROWS (the tests' own titles; the database is shared).
     * @return array{added:int, updated:int, unchanged:int}
     */
    public static function seed(PDO $pdo, ?array $rows = null): array
    {
        WorkProjects::ensure();
        ProjectActivity::ensure();
        PublicProjects::ensure();
        $have = [];
        foreach ($pdo->query('SELECT id, title FROM work_projects')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $have[self::key((string) $r['title'])] = (int) $r['id'];
        $out = ['added' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($rows ?? self::ROWS as $row) {
            $k = self::key(self::title($row));
            $pdo->beginTransaction();
            try {
                if (isset($have[$k])) {
                    $changed = self::fill($pdo, $have[$k], $row);
                    $out[$changed ? 'updated' : 'unchanged']++;
                } else {
                    $have[$k] = self::add($pdo, $row);
                    $out['added']++;
                }
                if ($pdo->inTransaction()) $pdo->commit();
            } catch (Throwable $t) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $t;
            }
        }
        return $out;
    }

    /** The row's own values, as a record holds them. */
    private static function want(array $row): array
    {
        $x = $row[6] ?? [];
        $y = (int) $row[0];
        return ['summary' => $row[5], 'parent_id' => self::parent($row[2]), 'starts_on' => (string) ($x['from'] ?? ($x['on'] ?? $y . '-01-01')),
                'ends_on' => (string) ($x['to'] ?? ($x['on'] ?? $y . '-12-31')), 'location' => (string) ($x['place'] ?? self::PLACE)];
    }

    private static function add(PDO $pdo, array $row): int
    {
        $w = self::want($row);
        $title = self::title($row);
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO work_projects (title, summary, parent_id, status, starts_on, ends_on, location, kind, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$title, $w['summary'], $w['parent_id'], 'completed', $w['starts_on'], $w['ends_on'], $w['location'], self::partners($row) ? 'collaborative' : 'general', 0, $now, $now]);
        $id = (int) $pdo->lastInsertId();
        self::event($pdo, $id, $row, $w);
        foreach (self::partners($row) as $v) self::partner($pdo, $id, $v);
        $pdo->prepare("INSERT INTO work_project_public (project_id, state, asked_by, asked_at) VALUES (?, 'asked', 0, ?)")->execute([$id, $now]);
        WorkProjects::audit('project_create_seed', $id, 'Added "' . $title . '" from the 2017-2025 Annual Report, waiting for review', 0);
        return $id;
    }

    /** Fill what an existing record lacks. @return bool whether anything changed */
    private static function fill(PDO $pdo, int $id, array $row): bool
    {
        $p = WorkProjects::get($pdo, $id);
        if (!$p) return false;
        $w = self::want($row);
        $set = [];
        if (mb_strlen(trim((string) $p['summary'])) < PublicProjects::SUMMARY_MIN) $set['summary'] = trim(trim((string) $p['summary']) . "\n\n" . $w['summary']);
        if ((int) $p['parent_id'] === 0 && $w['parent_id'] > 0) $set['parent_id'] = $w['parent_id'];
        if ((string) $p['starts_on'] === '' && (string) $p['ends_on'] === '') { $set['starts_on'] = $w['starts_on']; $set['ends_on'] = $w['ends_on']; }
        if (trim((string) $p['location']) === '') $set['location'] = $w['location'];
        $notes = [];
        if ($set) {
            $cols = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($set)));
            $pdo->prepare("UPDATE work_projects SET $cols, updated_at = ? WHERE id = ?")->execute([...array_values($set), gmdate('Y-m-d H:i:s'), $id]);
            $notes[] = implode(', ', array_keys($set));
        }
        $n = $pdo->prepare('SELECT COUNT(*) FROM work_project_events WHERE project_id = ?');
        $n->execute([$id]);
        if ((int) $n->fetchColumn() === 0) { self::event($pdo, $id, $row, $w); $notes[] = 'an event'; }
        $named = $pdo->prepare('SELECT name FROM work_project_partners WHERE project_id = ?');
        $named->execute([$id]);
        $listed = array_map(static fn($x) => self::key((string) $x), $named->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $added = 0;
        foreach (self::partners($row) as $v) if (!in_array(self::key($v[0]), $listed, true)) { self::partner($pdo, $id, $v); $added++; }
        if ($added) $notes[] = $added . ' partner(s)';
        if (!$notes) return false;
        WorkProjects::audit('project_fill_seed', $id, 'Filled in ' . implode('; ', $notes) . ' on "' . $p['title'] . '" from the 2017-2025 Annual Report', 0);
        /* Published already: what was just added shows, as any evidence does by default. */
        return true;
    }

    private static function event(PDO $pdo, int $id, array $row, array $w): void
    {
        $pdo->prepare('INSERT INTO work_project_events (project_id, title, kind, on_date, place, summary, attendance, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $row[1], $row[3], (string) ($row[6]['on'] ?? ''), $w['location'], '', (int) $row[4], 0, gmdate('Y-m-d H:i:s')]);
    }

    /**
     * Put right what the first seed wrote wrongly (see WRONG_PARTNERS). Returns how many
     * partners were removed and texts changed. Twice changes nothing.
     * @return array{removed:int, changed:int}
     */
    public static function correct(PDO $pdo): array
    {
        WorkProjects::ensure();
        $removed = $changed = 0;
        $pdo->beginTransaction();
        try {
            foreach (self::WRONG_PARTNERS as $year => $names) {
                $ids = $pdo->prepare("SELECT id FROM work_projects WHERE title LIKE ? AND created_by = 0");
                $ids->execute([$year . ' %']);
                foreach ($ids->fetchAll(PDO::FETCH_COLUMN) ?: [] as $pid) {
                    foreach ($names as $n) {
                        $d = $pdo->prepare('DELETE FROM work_project_partners WHERE project_id = ? AND name = ? AND added_by = 0');
                        $d->execute([(int) $pid, $n]);
                        if ($d->rowCount()) { $removed += $d->rowCount(); WorkProjects::audit('project_fix_seed', (int) $pid, 'Removed partner ' . $n . ' (not in the Annual Report)', 0); }
                    }
                }
            }
            foreach (self::OLD_TEXT['contribution'] as $old => $new) {
                $u = $pdo->prepare('UPDATE work_project_partners SET contribution = ? WHERE contribution = ? AND added_by = 0');
                $u->execute([$new, $old]);
                $changed += $u->rowCount();
            }
            foreach (self::COUNTS as $title => $n) {
                $u = $pdo->prepare('UPDATE work_project_events SET attendance = ? WHERE attendance = 0 AND created_by = 0 AND project_id IN (SELECT id FROM work_projects WHERE title = ? AND created_by = 0)');
                $u->execute([$n, $title]);
                $changed += $u->rowCount();
            }
            foreach (self::FIX_COUNTS as $title => [$was, $now]) {
                $u = $pdo->prepare('UPDATE work_project_events SET attendance = ? WHERE attendance = ? AND created_by = 0 AND project_id IN (SELECT id FROM work_projects WHERE title = ? AND created_by = 0)');
                $u->execute([$now, $was, $title]);
                if ($u->rowCount()) {
                    $changed += $u->rowCount();
                    $pid = $pdo->prepare('SELECT id FROM work_projects WHERE title = ? AND created_by = 0'); $pid->execute([$title]);
                    foreach ($pid->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) WorkProjects::audit('project_fix_seed', (int) $id, 'Reach corrected from ' . number_format($was) . ' to ' . number_format($now), 0);
                }
            }
            foreach (self::OLD_TEXT['summary'] as $old => $new) {
                $q = $pdo->prepare('SELECT id, summary FROM work_projects WHERE created_by = 0 AND summary LIKE ?');
                $q->execute(['%' . $old . '%']);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
                    $pdo->prepare('UPDATE work_projects SET summary = ? WHERE id = ?')->execute([str_replace($old, $new, (string) $p['summary']), (int) $p['id']]);
                    WorkProjects::audit('project_fix_seed', (int) $p['id'], 'Summary: removed what the Annual Report does not say', 0);
                    $changed++;
                }
            }
            if ($pdo->inTransaction()) $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return ['removed' => $removed, 'changed' => $changed];
    }

    private static function partner(PDO $pdo, int $id, array $v): void
    {
        $pdo->prepare('INSERT INTO work_project_partners (project_id, name, kind, contribution, url, added_by, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$id, $v[0], $v[1], $v[2], '', 0, gmdate('Y-m-d H:i:s')]);
    }

    private static function parent(string $slug): int
    {
        static $ids = [];
        if (!array_key_exists($slug, $ids)) $ids[$slug] = (int) ((class_exists('VolunteerProjects') ? VolunteerProjects::bySlug($slug) : null)['id'] ?? 0);
        return $ids[$slug];
    }

    /**
     * A title as a match key: its year, then its words without case or punctuation, so
     * "Alimosho Festival 2018" and "2018 alimosho-festival" are one record.
     */
    public static function key(string $t): string
    {
        $t = mb_strtolower($t);
        $year = preg_match('/\b((?:19|20)\d{2})\b/', $t, $m) ? $m[1] : '';
        if ($year !== '') $t = (string) preg_replace('/\b' . $year . '\b/', ' ', $t, 1);
        return $year . '|' . preg_replace('/[^a-z0-9]+/', '', $t);
    }
}
