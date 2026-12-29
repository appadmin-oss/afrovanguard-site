<?php
/**
 * lib/PartnerLogos.php — the logo or photo of an organisation (or person) that partners a
 * project, shown on every public record it appears on (ADR 0082).
 *
 * One logo per name, not per project: "AlimoshoTv.com" on five records is one organisation
 * with one logo, set once. A name matches case- and punctuation-blind (key()).
 *
 * Where a logo comes from, first that exists:
 *   1. one staff set in the Studio (table partner_logos), an image this site serves;
 *   2. one shipped with the site (BUNDLED, assets/img/partners/), each taken from the
 *      organisation's own website or official profile;
 *   3. none: the page shows the name's initials, as before.
 *
 * Setting one is a Studio action for management (`partner_logo_set` in admin/api.php):
 * POST with CSRF, audited, and refused to anyone who is on a project that lists the
 * partner (the same own-record rule as ProjectReview). Only an image this site serves
 * (/uploads/… or /assets/img/…) or the image store's https address is accepted.
 */
declare(strict_types=1);

final class PartnerLogos
{
    /** key() => served path. Filled from the organisations' own sites; see docs/adr/0082. */
    public const BUNDLED = [
        'alimoshotv-com' => '/assets/img/partners/alimoshotv-com.webp',                          // alimoshotv.com, its own icon
        'enterprise-development-centre' => '/assets/img/partners/enterprise-development-centre.webp', // edc.edu.ng, its share image
        'mastercard' => '/assets/img/partners/mastercard.svg',                                     // Wikimedia Commons, Mastercard's mark
        'lagos-state-ministry-of-education-district-1' => '/assets/img/partners/lagos-state-ministry-of-education-district-1.webp', // lagosstate.gov.ng, the state seal
    ];

    private static bool $ready = false;
    private static ?array $memo = null;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        try {
            $pdo = Database::pdo();
            Migrations::runSql($pdo, AV_ROOT . '/db/migrations/0044_partner_logos.main.sql');
        } catch (Throwable $e) { error_log('[partner-logos] ensure: ' . $e->getMessage()); }
    }

    public static function key(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(trim($name))), '-');
    }

    /** The logo for a name, or '' when there is none. */
    public static function url(string $name): string
    {
        $k = self::key($name);
        if ($k === '') return '';
        $set = self::all();
        if (isset($set[$k])) return $set[$k];
        $b = self::BUNDLED[$k] ?? '';
        return ($b !== '' && is_file(AV_ROOT . $b)) ? $b : '';
    }

    /** Every logo staff set: key => url. Read once a request. */
    public static function all(): array
    {
        if (self::$memo !== null) return self::$memo;
        self::ensure();
        self::$memo = [];
        try {
            foreach (Database::pdo()->query('SELECT name_key, url FROM partner_logos')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) self::$memo[(string) $r['name_key']] = (string) $r['url'];
        } catch (Throwable $e) { error_log('[partner-logos] all: ' . $e->getMessage()); }
        return self::$memo;
    }

    /** An image this site may show as a logo, or '' . */
    public static function clean(string $url): string
    {
        $url = av_safe_asset_url($url);
        if ($url === '') return '';
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (!preg_match('~\.(png|jpe?g|webp|svg|avif|gif)$~i', $path)) return '';
        if (str_starts_with($url, '/uploads/') || str_starts_with($url, '/assets/img/')) return $url;
        if (preg_match('~^https://res\.cloudinary\.com/~', $url)) return $url;
        return '';
    }

    /**
     * Set or remove (url '') a partner's logo.
     * @return array{ok:bool, code?:string, error?:string, url?:string}
     */
    public static function set(PDO $pdo, string $name, string $url, int $staffUid, string $actor = ''): array
    {
        self::ensure();
        $name = trim($name);
        $k = self::key($name);
        if ($k === '' || mb_strlen($name) > 190) return self::no('invalid', 'Name the partner.');
        $listed = $pdo->prepare('SELECT DISTINCT project_id, name FROM work_project_partners');
        $listed->execute();
        $projects = [];
        foreach ($listed->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) if (self::key((string) $r['name']) === $k) $projects[] = (int) $r['project_id'];
        if (!$projects) return self::no('not_found', 'No project lists ' . $name . ' as a partner.');
        if ($staffUid > 0) {
            foreach ($projects as $pid) {
                if (WorkProjects::role($pdo, $pid, $staffUid) !== '' && !AdminRoles::alone($staffUid, 'projects', 'Set the logo of a partner on a project they are on: ' . $name, 'project:' . $pid)) return self::no('own_record', 'You are on a project with ' . $name . ', so someone else sets its logo.');
            }
        }
        $was = self::all()[$k] ?? '';
        if ($url === '') {
            $pdo->prepare('DELETE FROM partner_logos WHERE name_key = ?')->execute([$k]);
            AdminAudit::log('projects', 'partner_logo_remove', $name, 'Took the logo off ' . $name, null, $actor ?: null, ['url' => [$was, '']]);
        } else {
            $clean = self::clean($url);
            if ($clean === '') return self::no('invalid', 'Upload a PNG, JPG, WebP or SVG image.');
            $pdo->prepare('DELETE FROM partner_logos WHERE name_key = ?')->execute([$k]);
            $pdo->prepare('INSERT INTO partner_logos (name_key, name, url, set_by, set_at) VALUES (?,?,?,?,?)')
                ->execute([$k, $name, $clean, $actor !== '' ? $actor : (string) $staffUid, gmdate('Y-m-d H:i:s')]);
            AdminAudit::log('projects', 'partner_logo_set', $name, 'Set the logo for ' . $name . ' (shown on ' . count(array_unique($projects)) . ' record(s))', null, $actor ?: null, ['url' => [$was, $clean]]);
            $url = $clean;
        }
        self::$memo = null;
        return ['ok' => true, 'url' => $url];
    }

    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
