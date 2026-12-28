<?php
/**
 * lib/ImpactReports.php — Afrovanguard's impact reports, read online (/reports/impact/).
 *
 * One edition per year from 2017 to 2025, and one for the whole period. Nothing here is typed
 * twice: the projects, their results and partners are lib/PastWork.php's rows (the 2017-2025
 * Annual Report); a project that is published links to its public record. What this file adds
 * is what the report says about each year as a whole:
 *   · its theme and story, in the report's words, tidied;
 *   · the people the year reached, where a report gives a number of its own. The 2022 and 2024
 *     chapters have none (the 2024 page repeats 2023's), so those years show the projects' own
 *     counts, labelled as such, and never a total nobody recorded. 2025's is the 2025 Impact
 *     Report's conclusion (12,520);
 *   · for 2024 and 2025, a chapter per expression from that year's own reports (CHAPTERS).
 * Money is left out: the report marks its generated / spent figures "Strictly Confidential".
 * So are its SWOT analysis and its people, for the same reason.
 *
 * Reports::ROWS lists each edition with 'web' => its address, so /reports/ shows it like any
 * report (ADR 0081).
 */
declare(strict_types=1);

final class ImpactReports
{
    public const FIRST = 2017;
    public const LAST = 2025;
    public const SOURCE = 'Afrovanguard 2017–2025 Annual Report';

    /** Each year's sources beyond the Annual Report: the report a chapter's figures come from. */
    public const SOURCES = [
        2024 => ['Street-To-Stardom Report 2024'],
        2025 => ['Afrovanguard 2025 Impact Report', 'Street-To-Stardom 2025 Donor Impact Report'],
    ];

    /** Partners a year's own report names beyond PastWork's rows (organisations only, no people). */
    public const PARTNERS = [
        2024 => ['Efforts Will School, Ejigbo'],
        2025 => ['Lagos State Ministry of Education, Education District 1', 'Scallop Media and Tech', 'MAM Academy', 'Simply Green Africa',
                 'Nigeria Connects', 'Penner Paul Foundation', 'STEO Technologies', 'Amala Ibadan', 'Effortswill School, Ejigbo'],
    ];

    /**
     * The years whose own reports go deeper than the Annual Report's one line a project: a chapter
     * per expression, in that report's words, tidied, with its counted figures. [expression slug,
     * heading, text, [[figure, what it counts], …]]. No money, no names of children or staff.
     */
    public const CHAPTERS = [
        2024 => [
            ['sts', 'School Storm: values in ten schools',
                'From March to April, volunteers took Afrovanguard’s seven core values (individuation, responsibility, diligence, faith, communal spirit, culture appreciation and accountability) into ten public secondary schools across Alimosho, including Igando, Ikotun, Ayobo, Egon and Tomia. The Lagos State Ministry of Education, Education District 1, approved the visits before they began.',
                [['10', 'public secondary schools']]],
            ['sts', 'Alimosho Summer School',
                'Four weeks in July and August at two centres, Alimosho Junior Grammar School and Ikotun Senior High School, training students in tech (coding, content creation), media (graphics, video editing, storytelling) and art (piano, guitar, drums, violin, drama, traditional dance). Members of the 2023 cohort came back as instructors, and MediaPro and Techome trainees used the school as their fieldwork. A three-day boot camp closed it, with sessions on financial education, leadership and technology.',
                [['86', 'participants'], ['30,000', 'people reached'], ['1,000+', 'leads'], ['12', 'volunteers']]],
            ['sts', 'Ogidi Ọmọ Concert & Exhibition',
                'The summer ended with the students on stage: performances, digital work and exhibitions that showed parents what their children had learnt, and a prize for the student who best lived the seven values. Five summer students joined the Next Generation Genius Club.',
                [['5', 'students into the NGG Club']]],
            ['sts', 'Next Generation Genius Club',
                'Community CEOs spent a Time-Out with the club, heard the students present their work, toured the training rooms and pledged support. One of them hosted the club on a day’s excursion to his school in Ejigbo and gave two members senior secondary scholarships there.',
                [['2', 'scholarships awarded']]],
            ['bec', 'Women in business, with the Enterprise Development Centre and Mastercard',
                'With the Enterprise Development Centre and Mastercard, who covered the full cost of training, we trained more than a thousand women in business.',
                [['1,000+', 'women trained'], ['92', 'in the cohort we ran'], ['350+', 'leads']]],
        ],
        2025 => [
            ['sts', 'School Storm: ten more schools',
                'In March and April volunteers took the seven core values into ten public secondary schools along the Ayobo, Ijaiye, Egbeda and Idimu axis, with the approval of the Lagos State Ministry of Education, Education District 1. Street-To-Stardom now runs as a pathway: School Storm, mentorship, summer training, then three years in the Next Generation Genius Club.',
                [['10', 'public secondary schools']]],
            ['sts', 'Summer School at four centres',
                'The Summer School doubled to four centres: Alagbado Junior Grammar School, Olorunfunmi Junior Grammar School, Alimosho Senior Grammar School and Orisumbare Senior Secondary School. Students learnt piano, guitar, drums, graphics, coding, dance and drama, catering, tie and dye, bead making and cap and fascinator making, taught in part by NGG alumni and MediaPro and Techome graduates. Ogidi Ọmọ 2025, “Dream Big or Die Small”, closed the summer.',
                [['86', 'participants'], ['10,000', 'people reached'], ['306', 'leads'], ['37', 'volunteers']]],
            ['sts', 'Next Generation Genius Club',
                'A second three-day boot camp, and CEO’s Time-Outs on excellence, values and solving real problems with leaders from the University of Leeds, Amala Ibadan and STEO Technologies. A patron and his US-based association gave one member a senior secondary scholarship at Effortswill School, Ejigbo.',
                [['45', 'members'], ['15', 'instructors'], ['1', 'scholarship awarded']]],
            ['mediapro', 'MediaPro, now online',
                'Training moved online to reach students who missed the physical sessions, with a 30-minute Community Advancement Masterclass before every class. Twelve students trained in sound engineering, cinematography, graphic design and video editing; more than 45 have trained since 2022.',
                [['45+', 'trained since 2022'], ['130', 'leads']]],
            ['techhome', 'Techome',
                'Run online alongside MediaPro, Techome trained students in cybersecurity, front-end and back-end development and data analysis, working on projects that propose solutions to community problems. Over 150 students have graduated since 2022.',
                [['150+', 'graduates since 2022'], ['200', 'leads']]],
            ['bec', 'Business Executive Club',
                'The Alimosho Online Market grew to 1,086 business owners. With Scallop Media and Tech we ran a three-month programme of digital business skills for women entrepreneurs and employability training with internships, and many participants found jobs. A five-week Business and Career Upgrade covered Google Workspace, Excel for data analysis and project management.',
                [['1,086', 'businesses on the online market'], ['50+', 'entrepreneurs trained'], ['440', 'leads']]],
            ['africa-gates', 'Africa G.A.T.E.S.',
                'A partnership with MAM Academy refined the MAM Auditor, a tool for assessing choral performance, through the BACMAC Choir’s auditions, and founded the Fellowship of Honorable Music and Arts Ministers for MAM Academy graduates. Africa G.A.T.E.S. also managed Green Root Naija for Simply Green Africa, a gathering on sustainable living.',
                [['1,000+', 'people reached at Green Root Naija']]],
            ['org', 'CACENTRE and the Next Generation Vanguard',
                'Our 8th anniversary opened the Community Advancement Centre in Ayobo. Donors equipped it with laptops, chairs and blinds, and Nigeria Connects and the Penner Paul Foundation added books to the community library. The Next Generation Vanguard programme gave young adults on IT, NYSC or out of school certified training in generative AI, Excel, Google Workspace and virtual communication.',
                [['8', 'years of Afrovanguard']]],
        ],
    ];

    /** [theme, story, people reached by the year (null: the report gives no number of its own)] */
    public const YEARS = [
        2017 => ['Recognising the community’s own',
            'Afrovanguard began with the community itself. Our first event set out what we stand for: clear goals, communication across every group, local empowerment, respect for culture, collaboration, and a lasting commitment. We recognised and awarded 40 local talents, fostering unity.', 966],
        2018 => ['Raising volunteer leaders',
            'We set out to nurture volunteer leaders who could make a positive impact and help steer the community away from crime. The task was challenging, and our determination did not waver: 150 members of the community joined the leadership programme.', 2500],
        2019 => ['Art, media and new talent',
            'We engaged the art and media worlds and used our events to attract new talent, building an agenda carried by trained volunteers. We worked with orphanages, nurtured cultural pride among the community’s children, and gave young people creative alternatives to abuse and vice.', 7200],
        2020 => ['Growth after COVID-19',
            'We reached further into the pool of talent in art, media and small and medium-sized business. After COVID-19, a business summit drove innovation, training built up start-ups and small businesses, and the Africa GATES team was inaugurated.', 1100],
        2021 => ['Into tech, with partners',
            'Strategic partnerships, Quanta Africa’s among them, and collaborators within the community took us into tech. Together we empowered more than 500 young people and cultivated influential figures in education, media, politics and more.', 3000],
        2022 => ['Responsibility, innovation and talent',
            'With Dr Famodun of Damns Consulting, we equipped start-ups, youths and teens with financial management skills. The #ResponsibilityNow campaign, the Alimosho Business Summit and the Choral Awards showed our commitment to community responsibility, innovation and talent.', null],
        2023 => ['Educate, innovate, transform',
            'Alimosho Careers, the Alimosho Online Market and the first Alimosho Summer School brought education and enterprise to more people than ever, and School Storm took our work into the community’s public schools.', 21000],
        2024 => ['Educate, innovate, transform',
            'School Storm returned to ten public secondary schools, the Summer School grew, and we trained more than 1,000 women in business with the Enterprise Development Centre and Mastercard. A trade fair and business awards celebrated the entrepreneurs changing their community.', null],
        2025 => ['Educate, innovate, upgrade',
            'The Summer School stretched to four centres and Street-To-Stardom closed the year with Ogidi Ọmọ. We built tools that communities and organisations can adopt (Van Quest Game, Vanguard OnePass, MAM Auditor), trained entrepreneurs in digital skills, opened the CACENTRE in Ayobo, started NextGen Vanguard and launched the Community Advancement Forum.', 12520],
    ];

    public static function has(int $year): bool { return isset(self::YEARS[$year]); }

    public static function url(?int $year = null): string { return '/reports/impact/' . ($year !== null ? $year . '/' : ''); }

    /**
     * One year: its theme, story, reach, and the projects it ran with their results.
     * @return array{year:int, theme:string, story:string, reached:?int, counted:int, projects:list<array>, partners:list<string>, expressions:list<string>, chapters:list<array>, sources:list<string>, prev:?int, next:?int}
     */
    public static function edition(int $year, ?PDO $pdo = null): array
    {
        [$theme, $story, $reached] = self::YEARS[$year];
        $inits = PublicProjects::initiatives();
        $links = self::links($pdo);
        $projects = []; $partners = []; $expr = []; $counted = 0;
        foreach (PastWork::ROWS as $r) {
            if ($r[0] !== $year) continue;
            $init = self::initiative($r[2]);
            $expr[$init] = $inits[$init]['name'];
            foreach (PastWork::partners($r) as $p) $partners[$p[0]] = $p[0];
            $counted += (int) $r[4];
            $projects[] = ['name' => $r[1], 'summary' => $r[5], 'n' => (int) $r[4], 'initiative' => $init, 'initiative_name' => $inits[$init]['name'],
                'art' => PublicProjects::art($init, 640), 'url' => $links[PastWork::key(PastWork::title($r))] ?? '', 'on' => (string) ($r[6]['on'] ?? ''),
                'place' => (string) ($r[6]['place'] ?? '')];
        }
        foreach (self::PARTNERS[$year] ?? [] as $p) $partners[$p] = $p;
        usort($projects, static fn($a, $b) => $b['n'] <=> $a['n']);
        $years = array_keys(self::YEARS);
        $i = array_search($year, $years, true);
        return ['year' => $year, 'theme' => $theme, 'story' => $story, 'reached' => $reached, 'counted' => $counted, 'projects' => $projects,
                'partners' => array_values($partners), 'expressions' => array_values($expr),
                'chapters' => self::chapters($year), 'sources' => array_merge([self::SOURCE], self::SOURCES[$year] ?? []),
                'prev' => $years[$i - 1] ?? null, 'next' => $years[$i + 1] ?? null];
    }

    /**
     * The whole period: every year's reach and projects, and the totals the report supports.
     * @return array{years:list<array>, projects:int, partners:int, expressions:int, reached:int, reached_years:int, top:list<array>}
     */
    public static function overview(?PDO $pdo = null): array
    {
        $years = []; $partners = []; $expr = []; $all = []; $projects = 0; $reached = 0; $ry = 0;
        foreach (array_keys(self::YEARS) as $y) {
            $e = self::edition($y, $pdo);
            $years[] = $e;
            $projects += count($e['projects']);
            foreach ($e['partners'] as $p) $partners[$p] = true;
            foreach ($e['projects'] as $p) { $expr[$p['initiative']] = true; $all[] = $p + ['year' => $y]; }
            if ($e['reached'] !== null) { $reached += $e['reached']; $ry++; }
        }
        usort($all, static fn($a, $b) => $b['n'] <=> $a['n']);
        return ['years' => $years, 'projects' => $projects, 'partners' => count($partners), 'expressions' => count($expr),
                'reached' => $reached, 'reached_years' => $ry, 'top' => array_slice($all, 0, 6)];
    }

    /** A year's chapters, each with its expression's name and art. */
    private static function chapters(int $year): array
    {
        $inits = PublicProjects::initiatives();
        $out = [];
        foreach (self::CHAPTERS[$year] ?? [] as [$init, $h, $text, $figs]) {
            $out[] = ['initiative' => $init, 'initiative_name' => $inits[$init]['name'] ?? 'Afrovanguard', 'heading' => $h, 'text' => $text,
                      'figures' => $figs, 'art' => PublicProjects::art($init, 640)];
        }
        return $out;
    }

    /** Problems with the data; the tests fail on any. */
    public static function problems(): array
    {
        $p = [];
        $inits = PublicProjects::initiatives();
        foreach (self::YEARS as $y => [$theme, $story, $n]) {
            if ($y < self::FIRST || $y > self::LAST) $p[] = "$y: outside " . self::FIRST . '–' . self::LAST;
            if (trim($theme) === '' || mb_strlen($story) < 120) $p[] = "$y: theme and a story of 120+ characters";
            if ($n !== null && $n < 1) $p[] = "$y: reach is a positive number or null";
        }
        foreach (self::CHAPTERS as $y => $list) {
            if (!isset(self::YEARS[$y])) $p[] = "chapters $y: not a year";
            foreach ($list as $i => $c) {
                if (count($c) !== 4 || !isset($inits[$c[0]])) { $p[] = "chapters $y#$i: [expression, heading, text, figures]"; continue; }
                if (mb_strlen($c[2]) < 120) $p[] = "chapters $y#$i: text under 120 characters";
                if (preg_match('/₦|\bN[0-9]|naira|[0-9](\.[0-9])?\s*[MK]\b/iu', $c[2] . json_encode($c[3]))) $p[] = "chapters $y#$i: money is left out";
                foreach ($c[3] as $f) if (count($f) !== 2 || !preg_match('/^[0-9][0-9,]*\+?$/', $f[0])) $p[] = "chapters $y#$i: figure '" . ($f[0] ?? '?') . "'";
            }
        }
        foreach (array_keys(self::PARTNERS) as $y) if (!isset(self::YEARS[$y])) $p[] = "partners $y: not a year";
        foreach (array_keys(self::SOURCES) as $y) if (!isset(self::YEARS[$y])) $p[] = "sources $y: not a year";
        return $p;
    }

    /** vol_projects slug → the expression it is shown under ('org' for work across Afrovanguard). */
    private static function initiative(string $slug): string
    {
        $inits = PublicProjects::initiatives();
        $slug = $slug === 'ngg' ? 'sts' : $slug;
        return isset($inits[$slug]) ? $slug : 'org';
    }

    /** Published records by match key → their address: a project in a report links to its record. */
    private static function links(?PDO $pdo): array
    {
        static $memo = null;
        if (!$pdo) return [];   /* no database, no links: and nothing cached, so a later call with one still finds them */
        if ($memo !== null) return $memo;
        $memo = [];
        try {
            PublicProjects::ensure();
            foreach ($pdo->query("SELECT p.id, p.title FROM work_projects p JOIN work_project_public x ON x.project_id = p.id WHERE x.state = 'published' AND p.status <> 'archived'")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $memo[PastWork::key((string) $r['title'])] = PublicProjects::url((int) $r['id'], (string) $r['title']);
            }
        } catch (Throwable $e) { error_log('[impact] links: ' . $e->getMessage()); }
        return $memo;
    }
}
