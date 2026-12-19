<?php
/**
 * lib/PersonImpact.php — a member's impact, as a record people can check, and how
 * their profile is offered to search engines (ADR 0026).
 *
 *   forMember($pdo, $m)     the impact record: dated statements, each with the link
 *                           that proves it (a project page, a certificate check, a
 *                           Diary article), read live from PersonRecord and the
 *                           commitment certificates (lib/MeetingDiary.php)
 *   indexable($m, $imp)     whether the profile should be in search engines: never
 *                           anyone under 18, and only a profile with something to say
 *                           (a real bio or a record). A thin page is served noindex
 *                           rather than offered to Google and Bing as an empty page.
 *   strength($m, $imp)      the portal's "How you appear in search" checklist
 *   jsonld(...)             schema.org ProfilePage + Person for the profile page:
 *                           only what the page shows (Google's rule), sameAs from the
 *                           links the person chose, the Diary articles they wrote as a
 *                           WriteAction count on this site, and their certificates
 *
 * Counts and links only, as on the profile. No CPI or commitment percentage: a
 * certificate says they met the standard, not by how much. A hidden record, and anyone
 * under 18, give no statements beyond the post they hold.
 */
declare(strict_types=1);

final class PersonImpact
{
    public const BIO_MIN = 80;   // characters of bio that make a profile worth indexing on its own

    public static function forMember(PDO $pdo, array $m, ?string $today = null): array
    {
        $today = $today ?: gmdate('Y-m-d');
        $rec = PersonRecord::forMember($pdo, $m, $today);
        $work = $rec['shown'] && !$rec['minor'] && $rec['uid'] > 0;
        $first = trim((string) (preg_split('/\s+/u', trim((string) $m['name']))[0] ?? ''));
        $role = function_exists('av_person_role_line') ? av_person_role_line($m) : (string) ($m['role'] ?? '');
        $where = PersonRecord::where($m);
        $s = [];
        $add = static function (string $kind, string $text, array $proof = []) use (&$s): void { $s[] = ['kind' => $kind, 'text' => $text, 'proof' => $proof]; };

        if ($role !== '') $add('post', $first . ' serves as ' . $role . ($where !== '' && !str_contains($role, $where) ? ' in ' . $where : '') . '.');
        if (preg_match('/^(\d{4})-(\d{2})/', $rec['since'], $mm)) {
            $years = (int) floor((strtotime($today) - strtotime($rec['since'])) / (365.25 * 86400));
            $add('since', 'With Afrovanguard since ' . date('F Y', (int) gmmktime(0, 0, 0, (int) $mm[2], 1, (int) $mm[1])) . ($years >= 1 ? ' (' . $years . ($years === 1 ? ' year' : ' years') . ')' : '') . '.');
        }
        $commit = [];
        if ($work) {
            $e = $rec['executed'];
            if ($rec['tasks'] > 0 || $e['total'] > 0) {
                $parts = array_filter([$e['led'] ? $e['led'] . ' led' : '', $e['collab'] ? $e['collab'] . ' collaborative' : '', $e['solo'] ? $e['solo'] . ' solo' : '']);
                $add('work', 'Completed ' . self::n($rec['tasks'], 'task') . ($e['total'] > 0 ? ' and executed ' . self::n($e['total'], 'project') . ' (' . implode(', ', $parts) . ')' : '') . '.');
            }
            foreach ($rec['projects'] as $p) $add('project', 'Serves on ' . $p['name'] . ($p['since'] !== '' ? ' since ' . self::month($p['since']) : '') . '.', $p['url'] !== '' ? [['label' => $p['name'], 'url' => $p['url']]] : []);
            foreach ($rec['teams'] as $t) $add('team', ($t['lead'] ? 'Leads ' : 'Member of ') . $t['name'] . ($t['since'] !== '' ? ' since ' . self::month($t['since']) : '') . '.');
            foreach ($rec['certs'] as $c) $add('certificate', 'Earned the ' . $c['course'] . ' certificate, ' . self::month($c['date']) . '.', [['label' => 'Check this certificate', 'url' => $c['verify']]]);
            $commit = self::commitment($pdo, $rec['uid']);
            if ($commit) $add('commitment', 'Met the Afrovanguard commitment standard (meetings and tasks kept) in ' . self::n(count($commit), 'quarter') . ': '
                . implode(', ', array_map(static fn($c) => str_replace('-', ' ', $c['quarter']), $commit)) . '.',
                array_map(static fn($c) => ['label' => 'Check ' . str_replace('-', ' ', $c['quarter']), 'url' => '/certificates/commitment.php?serial=' . rawurlencode($c['serial'])], $commit));
        }
        if ($rec['votm']) $add('votm', 'Volunteer of the Month, ' . $rec['votm']['label'] . '.');
        if ($rec['shown'] && $rec['writing']) $add('writing', 'Wrote ' . self::n(count($rec['writing']), 'article') . ' in the Afrovanguard Diary.',
            array_map(static fn($w) => ['label' => $w['title'], 'url' => $w['url']], $rec['writing']));

        return ['rec' => $rec, 'work' => $work, 'statements' => $s, 'commitment' => $commit, 'role' => $role, 'where' => $where, 'first' => $first];
    }

    /** Valid commitment certificates (lib/MeetingDiary.php), oldest first: quarter and serial only. */
    public static function commitment(PDO $pdo, int $uid): array
    {
        if ($uid <= 0 || !Database::tableExists('commitment_certificates')) return [];
        try {
            $st = $pdo->prepare("SELECT quarter, serial FROM commitment_certificates WHERE user_id = ? AND status = 'valid' ORDER BY quarter ASC");
            $st->execute([$uid]);
            return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) { return []; }
    }

    /** [bool, reason]: should search engines index this profile? */
    public static function indexable(array $m, array $imp): array
    {
        if ($imp['rec']['minor']) return [false, 'under 18: profiles of children are never offered to search engines'];
        if (mb_strlen(trim((string) $m['bio'])) >= self::BIO_MIN) return [true, ''];
        foreach ($imp['statements'] as $st) if (!in_array($st['kind'], ['post', 'since'], true)) return [true, ''];
        return [false, 'too little to say yet: add a bio, or show your record'];
    }

    /** The portal checklist: what makes a profile worth finding. */
    public static function strength(array $m, array $imp): array
    {
        [$idx, $why] = self::indexable($m, $imp);
        $items = [
            /* First, and flagged as important (ADR 0029): what they do is how people look for them. */
            ['ok' => trim((string) ($m['profession'] ?? '')) !== '', 'text' => 'Your profession (important): what you do for a living', 'important' => true],
            ['ok' => $m['photo'] !== '', 'text' => 'A photo (ask the team to add one)'],
            ['ok' => mb_strlen(trim((string) $m['bio'])) >= self::BIO_MIN, 'text' => 'A bio of a few sentences'],
            ['ok' => (bool) array_diff_key($m['socials'], ['email' => 1]), 'text' => 'At least one link, such as LinkedIn: search engines use it to know the profile is you'],
            ['ok' => $imp['work'], 'text' => 'Your record shown on your profile'],
        ];
        return ['indexable' => $idx, 'why' => $why, 'items' => $items, 'score' => count(array_filter(array_column($items, 'ok')))];
    }

    /** schema.org for the profile page. $abs turns a site path into an absolute URL. */
    public static function jsonld(array $m, array $imp, string $canonical, string $site, callable $abs, string $description): array
    {
        $rec = $imp['rec'];
        $p = ['@type' => 'Person', '@id' => $canonical . '#person', 'name' => $m['name'], 'url' => $canonical,
              'jobTitle' => $imp['role'], 'worksFor' => ['@id' => $site . '/#organization'], 'memberOf' => ['@id' => $site . '/#organization']];
        if ($description !== '') $p['description'] = mb_substr($description, 0, 300);
        if ($m['photo'] !== '') $p['image'] = $abs($m['photo']);   // a real photo only: never the initials placeholder
        if (trim((string) $m['location']) !== '') $p['homeLocation'] = ['@type' => 'Place', 'name' => trim((string) $m['location'])];
        $same = array_values(array_filter(array_diff_key($m['socials'], ['email' => 1]), static fn($u, $k) => function_exists('av_team_social_ok') && av_team_social_ok($k, $u), ARRAY_FILTER_USE_BOTH));
        if ($same) $p['sameAs'] = $same;
        if (trim((string) ($m['profession'] ?? '')) !== '') $p['hasOccupation'] = ['@type' => 'Occupation', 'name' => trim((string) $m['profession'])];
        if ($rec['minor']) return ['@type' => 'ProfilePage', '@id' => $canonical . '#webpage', 'url' => $canonical, 'mainEntity' => ['@type' => 'Person', 'name' => $m['name']]];
        if ($imp['work']) {
            if ($rec['certs']) $p['hasCredential'] = array_map(static fn($c) => ['@type' => 'EducationalOccupationalCredential', 'name' => $c['course'] . ' certificate',
                'credentialCategory' => 'certificate', 'url' => $abs($c['verify']), 'recognizedBy' => ['@id' => $site . '/#organization']], $rec['certs']);
            if ($rec['votm']) $p['award'] = ['Afrovanguard Volunteer of the Month, ' . $rec['votm']['label']];
        }
        if ($rec['shown'] && $rec['writing']) $p['agentInteractionStatistic'] = ['@type' => 'InteractionCounter',
            'interactionType' => 'https://schema.org/WriteAction', 'userInteractionCount' => count($rec['writing'])];
        $page = ['@type' => 'ProfilePage', '@id' => $canonical . '#webpage', 'url' => $canonical, 'inLanguage' => 'en-NG', 'mainEntity' => $p];
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($m['created_at'] ?? ''))) $page['dateCreated'] = substr((string) $m['created_at'], 0, 10);
        return $page;
    }

    /** The profile's absolute URLs that search engines should know about (sitemap, IndexNow). */
    public static function indexableUrls(PDO $pdo, string $site): array
    {
        if (!function_exists('av_team_public_rows')) require_once AV_ROOT . '/lib/people.php';
        $out = [];
        foreach (av_team_public_rows($pdo) as $r) {
            $m = av_team_member_dict($r);
            $imp = self::forMember($pdo, $m);
            if (!self::indexable($m, $imp)[0]) continue;
            $out[] = ['loc' => $site . av_person_url($m), 'img' => $m['photo'] !== '' ? (preg_match('~^https?://~', $m['photo']) ? $m['photo'] : $site . $m['photo']) : '',
                      'name' => $m['name'], 'sig' => md5(json_encode([$m['name'], $m['role'], $m['bio'], $m['photo'], $m['tagline'], $m['location'], $m['socials'], count($imp['statements'])]))];
        }
        return $out;
    }

    /**
     * The daily cron rung "people_search" (tasks/cron.php, the AI Ops board): keeps profiles
     * in search engines with nobody chasing it.
     *   1. IndexNow: submit the profiles that changed (Bing, Yandex, Naver, Seznam, Yep).
     *   2. The sitemap: rebuilt when any did, for Google.
     *   3. A nudge, once a month, to each listed adult member whose profile is too thin to
     *      be indexed, saying what to add. In the portal only (Notifications), never email.
     */
    public static function sweep(PDO $pdo, ?string $today = null): array
    {
        $today = $today ?: gmdate('Y-m-d');
        if ((string) (Database::metaGet('people_search_day') ?? '') === $today) return ['skipped' => 'ran today'];
        Database::metaSet('people_search_day', $today);
        $out = ['indexnow' => class_exists('IndexNow') ? IndexNow::syncPeople($pdo) : null, 'sitemap' => false, 'nudged' => 0];
        if (!empty($out['indexnow']['changed']) && class_exists('Sitemap')) $out['sitemap'] = Sitemap::rebuild();
        if (!function_exists('av_team_public_rows')) require_once AV_ROOT . '/lib/people.php';
        if (class_exists('Notifications')) {
            foreach (av_team_public_rows($pdo) as $r) {
                $m = av_team_member_dict($r);
                $imp = self::forMember($pdo, $m, $today);
                if ($imp['rec']['uid'] <= 0 || $imp['rec']['minor'] || self::indexable($m, $imp)[0]) continue;
                $id = Notifications::push($imp['rec']['uid'], 'people_search', 'Your People profile is not in search engines yet',
                    'Add a bio of a few sentences, or show your record, and Google and Bing can start listing it. "Draft my bio with AI" can write the first version for you.',
                    '/portal/#membership', 'people_search_' . $imp['rec']['uid'] . '_' . substr($today, 0, 7));
                if ($id > 0) $out['nudged']++;
            }
        }
        return $out;
    }

    private static function n(int $n, string $what): string { return $n . ' ' . $what . ($n === 1 ? '' : 's'); }

    private static function month(string $d): string
    {
        return preg_match('/^(\d{4})-(\d{2})/', $d, $m) ? date('F Y', (int) gmmktime(0, 0, 0, (int) $m[2], 1, (int) $m[1])) : $d;
    }
}
