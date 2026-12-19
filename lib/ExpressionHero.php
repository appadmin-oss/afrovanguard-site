<?php
declare(strict_types=1);
/**
 * lib/ExpressionHero.php — the hero at the top of each expression's page (ADR 0084).
 *
 * Every expression page (/projects/<slug>/, projects/_detail.php) opens with the site's own hero:
 * a full-width photo under the shade, the words over it, as on the home page. The pages differ by
 * their photo and words, never by layout or colour (the owner: "Use the website's brand. The
 * Afrovanguard website's hero style throughout"). Management staff change them in the Studio
 * (Project records → Expression pages):
 *
 *   image     a photo uploaded here, or a link starting https://   ('' = the content default)
 *   headline  the big line                                         ('' = the expression's name)
 *   intro     the line under it                                    ('' = its description)
 *
 * Only these three, and each falls back on its own: clearing a field puts its default back,
 * and clearing them all removes the row. Setting what is already set changes nothing and logs
 * nothing. Every change is audited with what it was and what it became.
 *
 * The photo is drawn at the size it is shown (Thumbs: 640 to 2560 wide, WebP where GD has it),
 * so a phone fetches a small copy and a high-density laptop a sharp one, never the 4–5 MB a phone
 * uploads and never stretched; see picture(). A photo of ours narrower than MIN_WIDTH is refused,
 * because a full-width hero would look blurry.
 *
 * No own-record refusal: an expression page is the organisation's, not a person's record (as
 * the gallery's albums are, lib/Gallery.php). Who may change it is the capability: management
 * staff only ('expression_hero_save' in $managementOnly, admin/api.php).
 */
final class ExpressionHero
{
    public const HEADLINE_MAX = 120;
    public const INTRO_MAX = 300;

    private const FIELDS = ['image', 'headline', 'intro'];
    /** The widths the hero photo is offered at (Thumbs::WIDTHS). */
    public const WIDTHS = [640, 960, 1280, 1920, 2560];
    /** A hero fills the screen, so a photo narrower than this looks soft on a laptop; it is refused. */
    public const MIN_WIDTH = 1600;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0046_expression_hero.main.sql');
    }

    /** The expressions that have a page here, keyed by slug. */
    public static function expressions(): array
    {
        require_once AV_ROOT . '/lib/avpj.php';
        return array_filter(avpj_projects(), static fn(array $p): bool => !empty($p['local']));
    }

    /** What staff have set for $slug: the three fields, each '' where nothing is set. */
    public static function stored(PDO $pdo, string $slug): array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT image, headline, intro FROM expression_hero WHERE slug = ?');
        $st->execute([$slug]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach (self::FIELDS as $f) $out[$f] = (string) ($r[$f] ?? '');
        return $out;
    }

    /**
     * The hero the page shows: what staff set, each field falling back to its default.
     * $p is the expression's entry in lib/projects_content.php.
     */
    public static function forPage(PDO $pdo, string $slug, array $p): array
    {
        $s = ['image' => '', 'headline' => '', 'intro' => ''];
        try { $s = self::stored($pdo, $slug); } catch (Throwable $e) { error_log('[expression hero] ' . $e->getMessage()); }
        return [
            'image'    => $s['image'] !== '' ? $s['image'] : (string) ($p['img'] ?? ''),
            'headline' => $s['headline'] !== '' ? $s['headline'] : (string) ($p['name'] ?? ''),
            'intro'    => $s['intro'] !== '' ? $s['intro'] : (string) ($p['d'] ?? ''),
            'custom'   => array_filter($s, static fn(string $v): bool => $v !== '') !== [],
        ];
    }

    /** Every expression with a page, for the Studio: its defaults, what is set, and what shows. */
    public static function overview(PDO $pdo): array
    {
        $out = [];
        foreach (self::expressions() as $slug => $p) {
            $out[] = ['slug' => $slug, 'name' => (string) $p['name'], 'href' => (string) $p['href'],
                'set' => self::stored($pdo, $slug), 'shown' => ($sh = self::forPage($pdo, $slug, $p)), 'thumb' => self::thumb($sh['image'], 320), 'width' => self::pixelWidth($sh['image']),
                'default' => ['image' => (string) $p['img'], 'headline' => (string) $p['name'], 'intro' => (string) $p['d']]];
        }
        return $out;
    }

    /**
     * Set the hero of $slug's page. $in holds the three fields; a missing or empty field means
     * "use the default". Management staff only (the capability is checked by admin/api.php);
     * audited, with the old and new values.
     */
    public static function set(PDO $pdo, string $slug, array $in, string $actor): array
    {
        self::ensure();
        $all = self::expressions();
        if (!isset($all[$slug])) return self::no('not_found', 'That expression has no page here.');

        $v = [];
        foreach (self::FIELDS as $f) {
            $x = $in[$f] ?? '';
            if (!is_string($x)) return self::no('invalid', 'Something in the form was not text. Reload the page and try again.');
            $v[$f] = trim((string) preg_replace('/\s+/u', ' ', $x));
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $v['headline'] . $v['intro']) === 1) return self::no('invalid', 'The headline and intro are plain text.');
        if (mb_strlen($v['headline']) > self::HEADLINE_MAX) return self::no('invalid', 'Keep the headline to ' . self::HEADLINE_MAX . ' characters.');
        if (mb_strlen($v['intro']) > self::INTRO_MAX) return self::no('invalid', 'Keep the intro to ' . self::INTRO_MAX . ' characters.');
        if ($v['image'] !== '' && (!preg_match('~^(https://[^\s"<>]{3,490}|/(?!/)[^\s"<>]{1,490})$~i', $v['image']) || av_safe_asset_url($v['image']) === '')) {
            return self::no('invalid', 'The photo is one uploaded here, or a link starting https://.');
        }
        $px = self::pixelWidth($v['image']);
        if ($px !== null && $px < self::MIN_WIDTH) {
            return self::no('too_small', 'This photo is ' . $px . ' pixels wide, so it would look blurry across the page. Upload one at least ' . self::MIN_WIDTH . ' pixels wide.');
        }

        $was = self::stored($pdo, $slug);
        if ($v === $was) return ['ok' => true, 'set' => $v, 'unchanged' => true];

        $pdo->prepare('DELETE FROM expression_hero WHERE slug = ?')->execute([$slug]);
        $reset = array_filter($v, static fn(string $x): bool => $x !== '') === [];
        if (!$reset) {
            $pdo->prepare('INSERT INTO expression_hero (slug, image, headline, intro, set_by, set_at) VALUES (?,?,?,?,?,?)')
                ->execute([$slug, $v['image'], $v['headline'], $v['intro'], mb_substr($actor, 0, 191), gmdate('Y-m-d H:i:s')]);
        }
        if (class_exists('AdminAudit')) {
            $diff = [];
            foreach (self::FIELDS as $f) if ($v[$f] !== $was[$f]) $diff[$f] = ['from' => $was[$f], 'to' => $v[$f]];
            try {
                AdminAudit::log('projects', $reset ? 'expression_hero_reset' : 'expression_hero_set', 'expression:' . $slug,
                    ($reset ? 'Put back the default hero of ' : 'Changed the hero of ') . $all[$slug]['name'], null, $actor, $diff);
            } catch (Throwable $e) { error_log('[expression hero] audit: ' . $e->getMessage()); }
        }
        return ['ok' => true, 'set' => $v, 'reset' => $reset];
    }

    /**
     * The hero photo as the page draws it: 'src' at 1920 wide and 'srcset' at WIDTHS, so a phone
     * fetches 640 and a desktop 1280. An upload of ours goes through /thumb.php (made once, cached
     * a year), a Cloudinary photo through Cloudinary; a site image (/Images/…) or another host is
     * left as it is, with no srcset.
     */
    public static function picture(string $src): array
    {
        $src = trim($src);
        if ($src === '' || !class_exists('Thumbs')) return ['src' => $src, 'srcset' => ''];
        return ['src' => Thumbs::url($src, 1920) ?: $src, 'srcset' => Thumbs::srcset($src, self::WIDTHS)];
    }

    /**
     * How wide a photo of ours is, in pixels: an upload under /uploads/, a site image under /Images/ or a committed one under /assets/img/.
     * null when it cannot be told here (another host, Cloudinary, a missing file); the Studio checks
     * those in the browser before uploading.
     */
    public static function pixelWidth(string $src): ?int
    {
        $path = (string) parse_url(trim($src), PHP_URL_PATH);
        if (preg_match('~^https?://~i', trim($src)) || !preg_match('~^/(uploads|Images|assets/img)/[A-Za-z0-9/._ -]+\.(?:jpe?g|png|webp|gif|avif)$~i', $path) || str_contains($path, '..')) return null;
        $file = AV_ROOT . $path;
        if (!is_file($file)) return null;
        $info = @getimagesize($file);
        return $info ? (int) $info[0] : null;
    }

    /** A small copy for the Studio's list (320 wide), not the full upload. */
    public static function thumb(string $src, int $w): string
    {
        return class_exists('Thumbs') ? (Thumbs::url($src, $w) ?: $src) : $src;
    }

    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
