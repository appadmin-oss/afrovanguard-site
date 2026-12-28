<?php
/**
 * lib/ExpressionReach.php — "Lives Reached": the reach of the seven Expressions added up (ADR 0144).
 *
 * Two sources, never the same people twice:
 *   · the impact reports, 2017 to 2025: every project the reports name, with the number it reached,
 *     under its Expression (ImpactReports, from lib/PastWork.php's rows);
 *   · published project records made by staff since (created_by > 0): the people at their events.
 *     The records the reports seeded (created_by = 0) are already counted in the first source.
 * Work under no Expression (the reports' "org" rows) is left out: the figure is the Expressions'.
 *
 * The home page, the About page and the Expressions page show it rounded down to the thousand
 * ("12,000+"). Those pages are static, so tools/stamp-reach.php writes the figure into them;
 * tests/expressionreach.test.php fails while any of them shows a stale number. Cron re-stamps
 * nothing: a deploy runs the tool.
 */
declare(strict_types=1);

final class ExpressionReach
{
    /** The pages that show the figure, each with the markup around it. */
    public const PAGES = ['index.html', 'about.html', 'expressions/index.html', 'donate.html', 'contact.html'];

    /** @return array<string,int> slug => people reached, in the Expressions' order */
    public static function byExpression(?PDO $pdo = null): array
    {
        require_once AV_ROOT . '/lib/avpj.php';
        $out = array_fill_keys(array_keys(avpj_projects()), 0);
        /* No database here: the counts need none, and the report's record links (cached once a request) are not wanted. */
        foreach (ImpactReports::overview(null)['years'] as $y) {
            foreach ($y['projects'] as $p) {
                if (isset($out[$p['initiative']])) $out[$p['initiative']] += (int) $p['n'];
            }
        }
        $pdo = $pdo ?? Database::pdo();
        try {
            PublicProjects::ensure();
            $rows = $pdo->query("SELECT p.id, p.parent_id FROM work_projects p JOIN work_project_public x ON x.project_id = p.id
                                 WHERE x.state = 'published' AND p.status <> 'archived' AND p.created_by > 0")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $n = $pdo->prepare('SELECT COALESCE(SUM(attendance), 0) FROM work_project_events WHERE project_id = ?');
            foreach ($rows as $r) {
                $slug = PublicProjects::initiativeOf((int) $r['parent_id']);
                if (!isset($out[$slug])) continue;
                $n->execute([(int) $r['id']]);
                $out[$slug] += (int) $n->fetchColumn();
            }
        } catch (Throwable $e) { error_log('[reach] records: ' . $e->getMessage()); }
        return $out;
    }

    public static function total(?PDO $pdo = null): int
    {
        return array_sum(self::byExpression($pdo));
    }

    /** "12,000+" below 1,000,000; the exact number when under a thousand. */
    public static function label(int $n): string
    {
        if ($n < 1000) return number_format($n);
        return number_format(intdiv($n, 1000) * 1000) . '+';
    }

    /**
     * Write the figure into the static pages. Only the number inside the Lives Reached markup
     * changes. Returns the pages it changed.
     * @return list<string>
     */
    public static function stamp(?string $label = null): array
    {
        $label = $label ?? self::label(self::total());
        $changed = [];
        foreach (self::PAGES as $rel) {
            $f = AV_ROOT . '/' . $rel;
            if (!is_file($f)) continue;
            $s = (string) file_get_contents($f);
            $new = self::apply($s, $label);
            if ($new !== $s) { file_put_contents($f, $new); $changed[] = $rel; }
        }
        return $changed;
    }

    /** Where the figure stands on a page: [regex with the number as group 2, text before it as group 1]. */
    private const SPOTS = [
        '~(data-avh-count=")([0-9][0-9,]*\+?)(?=">[0-9][0-9,]*\+?</d[it][v]?>(?:<div class="avh-stat-l">|<dd><b>)Lives Reached)~',
        '~(data-avh-count="[0-9][0-9,]*\+?">)([0-9][0-9,]*\+?)(?=</d[it][v]?>(?:<div class="avh-stat-l">|<dd><b>)Lives Reached)~',
        '~(<div class="avpj-stat-n av-num">)([0-9][0-9,]*\+?)(?=</div><div class="avpj-stat-l">Lives Reached)~',
        '~(>)([0-9][0-9,]*\+?)(?= Lives Reached<)~',
        '~(content="Lives Reached" />\s*<meta name="twitter:data1"\s+content=")([0-9][0-9,]*\+?)(?=")~',
        '~(mentorship; )([0-9][0-9,]*\+?)(?= lives reached)~',
        '~(data-cms="(?:donate-dd-1|contact-dd-10)">)([0-9][0-9,]*\+?)(?=<)~',
    ];

    /** The page with every Lives Reached figure set to $label. */
    public static function apply(string $html, string $label): string
    {
        $l = htmlspecialchars($label, ENT_QUOTES);
        foreach (self::SPOTS as $re) $html = (string) preg_replace($re, '${1}' . $l, $html);
        return $html;
    }

    /** The figures each page shows now, for the test. @return array<string,list<string>> */
    public static function shown(): array
    {
        $out = [];
        foreach (self::PAGES as $rel) {
            $s = (string) @file_get_contents(AV_ROOT . '/' . $rel);
            $out[$rel] = [];
            foreach (self::SPOTS as $re) if (preg_match_all($re, $s, $m)) array_push($out[$rel], ...$m[2]);
        }
        return $out;
    }
}
