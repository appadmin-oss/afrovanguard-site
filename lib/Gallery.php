<?php
declare(strict_types=1);

/**
 * lib/Gallery.php — the album at /gallery/ (ADR 0042).
 *
 * Two kinds of album, shown together, newest first:
 *   - the gallery's own: events, outreaches, get-togethers. Management staff make them in the
 *     Studio (Studio > People > Gallery), add photos with a caption and a description for screen
 *     readers, hide an album or take a photo out. The site's existing photographs are seeded as
 *     the first albums, once, so the page is never empty;
 *   - one per published project (lib/PublicProjects.php) that has photos its lead chose to show,
 *     under the same consent rules as the project's record.
 * Every staff change is audited (area 'gallery').
 */
final class Gallery
{
    public const TITLE_MAX = 120;
    public const BLURB_MAX = 500;
    public const CAPTION_MAX = 300;
    public const PHOTOS_MAX = 120;

    /** The site's own photographs as the first albums: [slug, title, blurb, initiative, date, [[file, caption]...]]. */
    private const SEED = [
        ['lagos-chapter-get-together-2024', 'Volunteers’ get-together, Lagos Chapter', 'The Lagos Chapter’s volunteers together at the end of 2024.', 'org', '2024-12-08', [
            ['Afrovanguard Volunteers Get-Together- Lagos ChapterOn December 8th, 2024, the Lagos Chapter of .webp', 'The Lagos Chapter, December 2024'],
            ['Afrovanguard Volunteers Get-Together- Lagos ChapterOn December 8th, 2024, the Lagos Chapter of  (1).webp', ''],
            ['Afrovanguard Volunteers Get-Together- Lagos ChapterOn December 8th, 2024, the Lagos Chapter of  (4).webp', ''],
            ['Afrovanguard Volunteers Get-Together- Lagos ChapterOn December 8th, 2024, the Lagos Chapter of  (5).webp', '']]],
        ['in-the-community', 'In the community', 'Programmes, outreaches and the young people they are for.', 'sts', '', [
            ['summer6.jpg', 'Character and accountability'], ['bootcamp1.png', 'Community programme, Alimosho'],
            ['summer1.png', ''], ['summer4.png', '']]],
        ['school-storm', 'School Storm', 'Outreach in Lagos secondary schools.', 'org', '', [
            ['storm2.jpg', 'School Storm, Lagos'], ['storm3.png', '']]],
        ['africa-gates', 'Africa GATES', 'Recognising the people who make a difference.', 'africa-gates', '', [
            ['gates1.png', 'On stage at Africa GATES'], ['gates2.png', '']]],
        ['culture-and-celebration', 'Culture and celebration', 'Dance, drums and days the community comes out together.', 'org', '', [
            ['culture1.png', 'Culture and dance'], ['alimosho.jpg', 'Nigeria at 60, Alimosho'], ['career1.png', 'Our volunteers']]],
    ];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        PublicProjects::ensure();   // runs 0027, which holds the gallery's tables too
        self::seed();
    }

    private static function seed(): void
    {
        $pdo = Database::pdo();
        if (!function_exists('avpj_img_alt')) require_once AV_ROOT . '/lib/avpj.php';
        $has = $pdo->prepare('SELECT id FROM gallery_albums WHERE slug = ?');
        foreach (self::SEED as $i => [$slug, $title, $blurb, $init, $date, $photos]) {
            $has->execute([$slug]);
            if ($has->fetchColumn()) continue;   // once: staff may have changed or hidden it since
            $now = gmdate('Y-m-d H:i:s');
            try {
                $pdo->prepare('INSERT INTO gallery_albums (slug, title, blurb, initiative, taken_on, sort, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
                    ->execute([$slug, $title, $blurb, $init, $date, 1000 + $i, 'system', $now, $now]);
            } catch (Throwable $e) { continue; }   // two requests seeding at once: the other one won
            $aid = (int) $pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO gallery_photos (album_id, url, caption, alt, sort, added_by, created_at) VALUES (?,?,?,?,?,?,?)');
            foreach ($photos as $k => [$file, $caption]) {
                $url = '/Images/' . $file;
                $ins->execute([$aid, '/Images/' . rawurlencode(pathinfo($file, PATHINFO_FILENAME)) . '.' . pathinfo($file, PATHINFO_EXTENSION), $caption, avpj_img_alt($url, $caption), $k, 'system', $now]);
            }
        }
    }

    /* ══ Reading ═════════════════════════════════════════════════════════ */

    /**
     * Every album the public sees: the gallery's own (not hidden, with photos) and published
     * projects' (with shown photos). Newest first, then the seeded ones.
     */
    public static function albums(PDO $pdo, bool $withPhotos = true): array
    {
        self::ensure();
        $inits = PublicProjects::initiatives();
        $out = [];
        $rows = $pdo->query('SELECT * FROM gallery_albums WHERE hidden = 0 ORDER BY sort, id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $a) {
            $photos = self::photos($pdo, (int) $a['id']);
            if (!$photos) continue;
            $init = isset($inits[(string) $a['initiative']]) ? (string) $a['initiative'] : 'org';
            $out[] = ['key' => 'a' . $a['id'], 'title' => (string) $a['title'], 'blurb' => (string) $a['blurb'],
                'initiative' => ['slug' => $init, 'name' => $inits[$init]['name']], 'date' => (string) $a['taken_on'], 'place' => (string) $a['place'],
                'cover' => $photos[0], 'count' => count($photos), 'photos' => $withPhotos ? $photos : [], 'record' => '', 'sort' => (int) $a['sort'],
                'kind' => 'album'];
        }
        foreach (PublicProjects::cards($pdo, '', 200) as $c) {
            $rec = PublicProjects::record($pdo, (int) $c['id']);
            if (!$rec || !$rec['photos']) continue;
            $photos = array_map(static fn($p) => ['url' => $p['url'], 'caption' => $p['caption'], 'alt' => $p['caption'] !== '' ? $p['caption'] : 'A photo from ' . $rec['title']], $rec['photos']);
            $out[] = ['key' => 'p' . $c['id'], 'title' => $c['title'], 'blurb' => $c['excerpt'], 'initiative' => ['slug' => $c['initiative']['slug'], 'name' => $c['initiative']['name']],
                'date' => $c['starts_on'], 'place' => $c['location'], 'cover' => $photos[0], 'count' => count($photos),
                'photos' => $withPhotos ? $photos : [], 'record' => $c['url'], 'sort' => 0, 'kind' => 'project'];
        }
        /* Newest dated first; undated seeded albums after, in their own order. */
        usort($out, static function ($a, $b) {
            if (($a['date'] === '') !== ($b['date'] === '')) return $a['date'] === '' ? 1 : -1;
            return strcmp($b['date'], $a['date']) ?: ($a['sort'] <=> $b['sort']);
        });
        return array_map(static function ($a) {
            unset($a['sort']);
            $a['url'] = self::albumUrl($a);
            $a['photos'] = array_map(static fn($p) => $p + self::size((string) $p['url']), $a['photos']);
            $a['cover'] = $a['cover'] + self::size((string) $a['cover']['url']);
            return $a;
        }, $out);
    }

    /** An album's own page: /gallery/<key>-<title words>/ (a3, p12: gallery album or project record). */
    public static function albumUrl(array $a): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $a['title'])), '-');
        return '/gallery/' . $a['key'] . ($slug !== '' ? '-' . substr($slug, 0, 60) : '') . '/';
    }

    /** One album by its key, with its photos; null when it is not public. */
    public static function find(PDO $pdo, string $key): ?array
    {
        if (!preg_match('/^[ap][0-9]+$/', $key)) return null;
        foreach (self::albums($pdo) as $a) if ($a['key'] === $key) return $a;
        return null;
    }

    /**
     * A photo's width and height, so its album lays it out at its own shape before it loads
     * (no jump, never cropped). Read from the file for the site's own photos; 3:2 otherwise
     * (assets/site/gallery.js corrects it once the photo arrives).
     * @return array{w:int, h:int}
     */
    public static function size(string $url): array
    {
        static $memo = [];
        if (isset($memo[$url])) return $memo[$url];
        $w = 1500; $h = 1000;
        $path = parse_url($url, PHP_URL_PATH);
        if (str_starts_with($url, '/') && !str_starts_with($url, '//') && is_string($path) && !str_contains($path, '..')) {
            $file = AV_ROOT . rawurldecode($path);
            if (is_file($file) && ($d = @getimagesize($file)) && $d[0] > 0 && $d[1] > 0) { $w = (int) $d[0]; $h = (int) $d[1]; }
        }
        return $memo[$url] = ['w' => $w, 'h' => $h];
    }

    /** @return list<array{id:int, url:string, caption:string, alt:string}> */
    public static function photos(PDO $pdo, int $albumId): array
    {
        $st = $pdo->prepare('SELECT id, url, caption, alt FROM gallery_photos WHERE album_id = ? ORDER BY sort, id');
        $st->execute([$albumId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
            if (!self::urlOk((string) $p['url'])) continue;
            $out[] = ['id' => (int) $p['id'], 'url' => (string) $p['url'], 'caption' => (string) $p['caption'], 'alt' => (string) ($p['alt'] ?: $p['caption'])];
        }
        return $out;
    }

    /* ══ Staff ═══════════════════════════════════════════════════════════ */

    public static function staffList(PDO $pdo): array
    {
        self::ensure();
        $rows = $pdo->query('SELECT a.*, (SELECT COUNT(*) FROM gallery_photos p WHERE p.album_id = a.id) AS n FROM gallery_albums a ORDER BY a.sort, a.id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static fn($a) => ['id' => (int) $a['id'], 'title' => (string) $a['title'], 'blurb' => (string) $a['blurb'], 'initiative' => (string) $a['initiative'],
            'date' => (string) $a['taken_on'], 'place' => (string) $a['place'], 'hidden' => (int) $a['hidden'] === 1, 'count' => (int) $a['n'],
            'photos' => self::photos($pdo, (int) $a['id'])], $rows);
    }

    /** Make or change an album. */
    public static function saveAlbum(PDO $pdo, array $in, string $actor): array
    {
        self::ensure();
        $title = WorkProjects::clean((string) ($in['title'] ?? ''));
        $blurb = WorkProjects::clean((string) ($in['blurb'] ?? ''));
        $place = WorkProjects::clean((string) ($in['place'] ?? ''));
        $date = (string) ($in['date'] ?? '');
        $init = (string) ($in['initiative'] ?? 'org');
        if (mb_strlen($title) < 3 || mb_strlen($title) > self::TITLE_MAX) return self::no('invalid', 'Give the album a title of 3 to ' . self::TITLE_MAX . ' characters.');
        if (mb_strlen($blurb) > self::BLURB_MAX) return self::no('invalid', 'Keep the description under ' . self::BLURB_MAX . ' characters.');
        if (mb_strlen($place) > 120) return self::no('invalid', 'Keep the place under 120 characters.');
        if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) return self::no('invalid', 'The date is YYYY-MM-DD.');
        if (!isset(PublicProjects::initiatives()[$init])) return self::no('invalid', 'Choose an expression, or "Across Afrovanguard".');
        $now = gmdate('Y-m-d H:i:s');
        $id = (int) ($in['id'] ?? 0);
        if ($id > 0) {
            if (!self::album($pdo, $id)) return self::no('not_found', 'That album no longer exists.');
            $pdo->prepare('UPDATE gallery_albums SET title = ?, blurb = ?, initiative = ?, taken_on = ?, place = ?, updated_at = ? WHERE id = ?')->execute([$title, $blurb, $init, $date, $place, $now, $id]);
            self::audit('album_edit', $id, 'Edited the album "' . $title . '"', $actor);
            return ['ok' => true, 'id' => $id];
        }
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-') . '-' . bin2hex(random_bytes(3));
        $pdo->prepare('INSERT INTO gallery_albums (slug, title, blurb, initiative, taken_on, place, sort, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$slug, $title, $blurb, $init, $date, $place, 0, $actor, $now, $now]);
        $id = (int) $pdo->lastInsertId();
        self::audit('album_create', $id, 'Made the album "' . $title . '"', $actor);
        return ['ok' => true, 'id' => $id];
    }

    public static function hideAlbum(PDO $pdo, int $id, bool $hide, string $actor): array
    {
        $a = self::album($pdo, $id);
        if (!$a) return self::no('not_found', 'That album no longer exists.');
        $pdo->prepare('UPDATE gallery_albums SET hidden = ?, updated_at = ? WHERE id = ?')->execute([$hide ? 1 : 0, gmdate('Y-m-d H:i:s'), $id]);
        self::audit($hide ? 'album_hide' : 'album_show', $id, ($hide ? 'Hid' : 'Showed') . ' the album "' . $a['title'] . '"', $actor);
        return ['ok' => true];
    }

    /** Add a photo by URL (a file is uploaded first through the Studio's upload action). */
    public static function addPhoto(PDO $pdo, int $albumId, string $url, string $caption, string $alt, string $actor): array
    {
        $a = self::album($pdo, $albumId);
        if (!$a) return self::no('not_found', 'That album no longer exists.');
        $url = trim($url);
        $caption = WorkProjects::clean($caption);
        $alt = WorkProjects::clean($alt);
        if (!self::urlOk($url)) return self::no('invalid', 'Upload a JPEG, PNG or WebP, or paste its https:// address.');
        if (mb_strlen($caption) > self::CAPTION_MAX) return self::no('invalid', 'Keep the caption under ' . self::CAPTION_MAX . ' characters.');
        if (mb_strlen($alt) < 5 || mb_strlen($alt) > 300) return self::no('invalid', 'Describe the photo for people who cannot see it (5 to 300 characters).');
        $n = $pdo->prepare('SELECT COUNT(*) FROM gallery_photos WHERE album_id = ?');
        $n->execute([$albumId]);
        $count = (int) $n->fetchColumn();
        if ($count >= self::PHOTOS_MAX) return self::no('full', 'An album holds ' . self::PHOTOS_MAX . ' photos. Start another.');
        $pdo->prepare('INSERT INTO gallery_photos (album_id, url, caption, alt, sort, added_by, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$albumId, $url, $caption, $alt, $count, $actor, gmdate('Y-m-d H:i:s')]);
        $pid = (int) $pdo->lastInsertId();   // before the audit row, which would change it
        $pdo->prepare('UPDATE gallery_albums SET updated_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $albumId]);
        self::audit('photo_add', $albumId, 'Added a photo to "' . $a['title'] . '"', $actor);
        return ['ok' => true, 'id' => $pid];
    }

    public static function removePhoto(PDO $pdo, int $photoId, string $actor): array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT * FROM gallery_photos WHERE id = ?');
        $st->execute([$photoId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) return self::no('not_found', 'That photo is no longer in the album.');
        $pdo->prepare('DELETE FROM gallery_photos WHERE id = ?')->execute([$photoId]);
        self::audit('photo_remove', (int) $p['album_id'], 'Took a photo out (' . $p['url'] . ')', $actor);
        return ['ok' => true];
    }

    public static function album(PDO $pdo, int $id): ?array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT * FROM gallery_albums WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** A site path or an https address to a JPEG, PNG or WebP (or a Cloudinary image). */
    public static function urlOk(string $url): bool
    {
        if ($url === '' || strlen($url) > 500 || str_starts_with($url, '//')) return false;
        if (!preg_match('#^(/[A-Za-z0-9._~%/()\-]+|https://[^\s"<>]+)$#', $url)) return false;
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        return (bool) preg_match('/\.(jpe?g|png|webp)$/', $path) || str_contains($url, 'res.cloudinary.com/');
    }

    private static function audit(string $action, int $albumId, string $detail, string $actor): void
    {
        if (!class_exists('AdminAudit')) return;
        try { AdminAudit::log('gallery', $action, 'album:' . $albumId, $detail, null, $actor); } catch (Throwable $e) {}
    }

    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
