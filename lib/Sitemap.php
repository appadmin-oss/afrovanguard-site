<?php
/**
 * lib/Sitemap.php — auto-maintained sitemap.xml + robots.txt.
 *
 * Writes physical files at the document root so they are authoritative
 * (WordPress can never override a real file). Rebuilt automatically when
 * content changes (admin saves) and lazily refreshed on the public index
 * pages. Best-effort: if the docroot isn't writable, the committed files
 * remain in place and nothing breaks.
 */
declare(strict_types=1);

final class Sitemap
{
    private const STATIC_PAGES = [
        ['', '1.0', 'weekly'],
        ['about.html', '0.8', 'monthly'],
        ['how-it-works', '0.7', 'monthly'],
        ['people/', '0.6', 'monthly'],
        ['people/organogram/', '0.5', 'monthly'],
        ['ethos/', '0.9', 'monthly'],
        ['anthem/', '0.6', 'yearly'],          // the anthem and creed (2026-12-05)
        ['philosophy/', '0.8', 'yearly'],      // Afrovanguardism: the seven tenets (2026-12-08)
        ['constitution/', '0.7', 'yearly'],    // public from ADR 0115
        ['academy/', '0.9', 'weekly'],
        ['academy/ngv/', '0.9', 'weekly'],
        ['academy/dns/', '0.9', 'weekly'],
        ['diary/', '0.9', 'weekly'],
        ['expressions/', '0.8', 'monthly'],          // the expressions hub (ADR 0079)
        ['projects/records/', '0.7', 'weekly'],      // every published project (ADR 0078)
        ['projects/across/', '0.6', 'monthly'],      // work across Afrovanguard (ADR 0078)
        ['projects/sts/', '0.7', 'monthly'],
        ['projects/sts/lcasp/', '0.8', 'monthly'],   // LCASP 2027 (2026-12-11)
        ['projects/techhome/', '0.7', 'monthly'],
        ['projects/mediapro/', '0.7', 'monthly'],
        ['projects/bec/', '0.6', 'monthly'],
        ['projects/career-hub/', '0.6', 'monthly'],
        ['projects/kap/', '0.6', 'monthly'],
        ['projects/partners/', '0.7', 'monthly'],   // the record for partners (ADR 0042)
        ['partner/', '0.6', 'yearly'],              // the partnership enquiry form (ADR 0048)
        ['gallery/', '0.6', 'weekly'],              // the photo albums (ADR 0042)
        ['testimonials/', '0.6', 'weekly'],
        ['franchise', '0.6', 'monthly'],
        ['events/', '0.7', 'weekly'],
        ['events/calendar/', '0.6', 'daily'],
        ['coi/become-a-mentor/', '0.7', 'monthly'],
        ['coi/start/', '0.7', 'monthly'],
        ['contact.html', '0.5', 'yearly'],
        ['donate/', '0.8', 'monthly'],
        ['reports/', '0.6', 'monthly'],
        ['reports/impact/', '0.6', 'yearly'],   // impact reports read online; the years follow (ADR 0081)
        ['IQ/', '0.5', 'monthly'],
        ['academy/programmes/', '0.7', 'weekly'],
        ['privacy-policy/', '0.3', 'yearly'],
        ['terms/', '0.3', 'yearly'],
        ['accessibility/', '0.3', 'yearly'],   // the accessibility statement (2026-11-11)
        ['give/', '0.9', 'daily'],
    ];

    /**
     * Below this many URLs in the existing file, a shrink is not evidence of
     * anything — a nearly-empty sitemap is what a genuinely new site has.
     */
    private const COLLAPSE_FLOOR = 8;

    /**
     * Rebuild sitemap.xml + robots.txt. Returns true if the sitemap was written.
     *
     * This publishes a real file in the web root, generated from whatever database
     * happens to be connected — so it is trusted only when there is reason to trust
     * it. `$force` bypasses the checks for a deliberate regeneration.
     *
     * @see refuseReason() for what it declines to publish, and why.
     */
    public static function rebuild(bool $force = false): bool
    {
        $xml = self::buildXml();
        if (!$force) {
            $why = self::refuseReason($xml);
            if ($why !== '') { error_log('[sitemap] not rebuilt — ' . $why); return false; }
        }
        $ok = @file_put_contents(AV_ROOT . '/sitemap.xml', $xml, LOCK_EX) !== false;
        @file_put_contents(AV_ROOT . '/robots.txt', self::buildRobots(), LOCK_EX);
        return $ok;
    }

    /**
     * Why this rebuild should not be published — '' when it is fine to write.
     *
     * Two things can make a rebuild destructive, and neither is hypothetical: a
     * test run or a CLI script pointed at a scratch database will happily
     * regenerate the live sitemap from fixture content, and a half-migrated or
     * unreachable database will regenerate it from almost nothing. Both replace a
     * correct file with a wrong one, and the wrong one is what search engines read.
     */
    public static function refuseReason(string $xml): string
    {
        $lock = strtolower(trim((string) (getenv('AV_SITEMAP_LOCK') ?: '')));
        if (in_array($lock, ['1', 'true', 'yes', 'on'], true)) return 'AV_SITEMAP_LOCK is set.';

        // A SQLite database outside this installation is not this site's data.
        // This is the case that matters in practice: the test suite and any CLI
        // run with AV_DB_PATH overridden both land here.
        $db = self::activeSqlitePath();
        if ($db !== '' && !self::insideRoot($db)) {
            return 'the active SQLite database (' . $db . ') is outside the installation, so its content is not this site\'s.';
        }

        // Content-based, and therefore driver-agnostic — it covers MySQL and
        // Postgres too, where there is no path to compare. A sitemap that has
        // collapsed is the signature of reading the wrong database, a migration
        // that half-ran, or a connection that failed into an empty fallback.
        $prevFile = AV_ROOT . '/sitemap.xml';
        if (is_file($prevFile)) {
            $prev = self::countLocs((string) @file_get_contents($prevFile));
            $now  = self::countLocs($xml);
            if ($prev >= self::COLLAPSE_FLOOR && $now < (int) ceil($prev / 2)) {
                return 'it would fall from ' . $prev . ' URLs to ' . $now . ', which reads as a database problem rather than a content change.';
            }
        }
        return '';
    }

    /** The SQLite file currently in use, or '' when the database is not SQLite. */
    private static function activeSqlitePath(): string
    {
        try { if (class_exists('Database') && Database::driver() !== 'sqlite') return ''; }
        catch (Throwable $e) { /* not connected yet — fall through to the path */ }
        return defined('AV_DB_PATH') ? (string) AV_DB_PATH : '';
    }

    /** Is $path inside the installation directory? */
    private static function insideRoot(string $path): bool
    {
        $root = realpath(AV_ROOT);
        // realpath() is null for a database that does not exist yet, so compare the
        // directory instead — the intent is "does it live here", not "is it there".
        $dir = realpath(dirname($path));
        return $root !== false && $dir !== false
            && ($dir === $root || strncmp($dir, $root . DIRECTORY_SEPARATOR, strlen($root) + 1) === 0);
    }

    /** How many <loc> entries a sitemap document carries. */
    private static function countLocs(string $xml): int
    {
        return preg_match_all('~<loc>~', $xml);
    }

    /** Rebuild only if the sitemap is missing or older than $maxAge seconds. */
    public static function ensureFresh(int $maxAge = 3600): void
    {
        $f = AV_ROOT . '/sitemap.xml';
        if (!is_file($f) || (time() - (int) @filemtime($f)) > $maxAge) {
            self::rebuild();
        }
    }

    private static function buildXml(): string
    {
        $S = rtrim(SITE_URL, '/');
        $esc = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $rows = [];
        foreach (self::STATIC_PAGES as [$path, $pri, $freq]) {
            $img = $title = '';
            if ($path === 'ethos/') {
                $img = "$S/assets/img/ethos-og.webp";
            } elseif ($path === 'academy/dns/') {
                // The summit's card is generated (academy/dns/og.php), so the
                // sitemap can point at it the same way course pages do.
                $img = "$S/academy/dns/og.png";
                $title = class_exists('Summit')
                    ? Summit::facts()['name'] . ' ' . Summit::facts()['edition'] : '';
            }
            $rows[] = ['loc' => "$S/$path", 'pri' => $pri, 'freq' => $freq, 'img' => $img, 'title' => $title];
        }
        if (class_exists('ImpactReports')) {                  // each year's impact report (ADR 0081)
            foreach (array_keys(ImpactReports::YEARS) as $y) {
                $rows[] = ['loc' => $S . ImpactReports::url($y), 'pri' => '0.5', 'freq' => 'yearly', 'img' => '', 'title' => ''];
            }
        }
        try {
            foreach ((new DiaryRepository())->all() as $a) {
                $rows[] = ['loc' => "$S/diary/{$a['slug']}/", 'pri' => $a['featured'] ? '0.8' : '0.7',
                    'freq' => 'monthly', 'lastmod' => $a['published_at'], 'img' => "$S/diary/og/{$a['slug']}.png", 'title' => $a['title']];
            }
        } catch (Throwable $e) {}
        /* Appeals. `daily` is honest rather than optimistic: the figures on an
           appeal page move whenever somebody gives, and a crawler that re-reads
           it is re-reading a number that has genuinely changed. Each carries its
           generated share card, which is what turns a result into a tap. */
        try {
            if (class_exists('Appeals')) {
                foreach (Appeals::published(200) as $a) {
                    if ((string) $a['status'] === 'closed') continue;
                    $rows[] = [
                        'loc'  => "$S/give/{$a['slug']}/",
                        'pri'  => !empty($a['urgent']) ? '0.9' : (!empty($a['featured']) ? '0.8' : '0.7'),
                        'freq' => 'daily',
                        'lastmod' => $a['updated_at'] ? gmdate('Y-m-d', (int) strtotime((string) $a['updated_at'])) : '',
                        'img'  => "$S/give/og/{$a['slug']}.png",
                        'title' => (string) $a['title'],
                    ];
                }
            }
        } catch (Throwable $e) {}
        /* People profiles with something to say, never anyone under 18 (lib/PersonImpact.php, ADR 0026).
           Thin profiles stay out and are served noindex until they fill in. */
        try {
            if (class_exists('PersonImpact')) {
                foreach (PersonImpact::indexableUrls(Database::pdo(), $S) as $p) {
                    $rows[] = ['loc' => $p['loc'], 'pri' => '0.5', 'freq' => 'monthly', 'img' => $p['img'], 'title' => $p['img'] !== '' ? 'Portrait of ' . $p['name'] : ''];
                }
            }
        } catch (Throwable $e) {}
        /* Published project records (ADR 0042), with their cover photograph. */
        try {
            if (class_exists('PublicProjects')) {
                foreach (PublicProjects::cards(Database::pdo(), '', 500) as $c) {
                    $cov = (string) ($c['cover']['url'] ?? '');
                    $rows[] = ['loc' => $S . $c['url'], 'pri' => '0.6', 'freq' => 'monthly', 'lastmod' => $c['updated'],
                        'img' => $cov === '' ? '' : (str_starts_with($cov, 'http') ? $cov : $S . $cov), 'title' => $cov === '' ? '' : $c['title']];
                }
            }
        } catch (Throwable $e) {}
        /* Each album's own page (ADR 0045), with its cover photograph. */
        try {
            if (class_exists('Gallery')) {
                foreach (Gallery::albums(Database::pdo(), false) as $al) {
                    $cov = (string) ($al['cover']['url'] ?? '');
                    $rows[] = ['loc' => $S . $al['url'], 'pri' => '0.5', 'freq' => 'monthly', 'lastmod' => '',
                        'img' => $cov === '' ? '' : (str_starts_with($cov, 'http') ? $cov : $S . $cov), 'title' => $cov === '' ? '' : $al['title']];
                }
            }
        } catch (Throwable $e) {}
        try {
            foreach ((new AcademyRepository())->all() as $c) {
                $rows[] = ['loc' => "$S/academy/{$c['slug']}/", 'pri' => $c['featured'] ? '0.8' : '0.7', 'freq' => 'monthly',
                    'img' => "$S/academy/og/{$c['slug']}.png", 'title' => $c['title']];
            }
        } catch (Throwable $e) {}

        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
             . '<!-- Auto-generated by the custom app · authoritative real file (WordPress cannot override). -->' . "\n"
             . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
        foreach ($rows as $r) {
            $out .= "  <url>\n    <loc>" . $esc($r['loc']) . "</loc>\n";
            if (!empty($r['lastmod'])) $out .= "    <lastmod>" . $esc($r['lastmod']) . "</lastmod>\n";
            $out .= "    <changefreq>{$r['freq']}</changefreq>\n    <priority>{$r['pri']}</priority>\n";
            if (!empty($r['img'])) {
                $out .= "    <image:image><image:loc>" . $esc($r['img']) . "</image:loc>";
                if (!empty($r['title'])) $out .= "<image:title>" . $esc($r['title']) . "</image:title>";
                $out .= "</image:image>\n";
            }
            $out .= "  </url>\n";
        }
        return $out . "</urlset>\n";
    }

    private static function buildRobots(): string
    {
        $S = rtrim(SITE_URL, '/');
        return "# Afrovanguard — robots.txt (auto-maintained by the custom app; authoritative real file)\n"
            . "User-agent: *\nAllow: /\n\n"
            . "# Server internals (also blocked at directory level)\n"
            . "Disallow: /lib/\nDisallow: /db/\nDisallow: /admin/\nDisallow: /error.php\n\n"
            . "# Search engines and AI assistants (GPTBot, ClaudeBot, PerplexityBot,\n"
            . "# Google-Extended…) are welcome: the rules above apply to all. A plain\n"
            . "# summary of who we are and where things are: $S/llms.txt\n\n"
            . "Sitemap: $S/sitemap.xml\nSitemap: $S/diary/sitemap.xml\nSitemap: $S/academy/sitemap.xml\n";
    }
}
