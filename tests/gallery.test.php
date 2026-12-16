<?php
/**
 * tests/gallery.test.php — the photo gallery (lib/Gallery.php, gallery/index.php, ADR 0042).
 *
 * Pinned: an album needs a real title, a real date and a known initiative; a photo needs a
 * description for people who cannot see it and an address that is a site path or https to a
 * JPEG, PNG or WebP (never javascript:, http:, //host or SVG); an album holds at most
 * PHOTOS_MAX photos; hidden and empty albums are not shown; project albums come only from
 * published records; every change is audited; the page renders and escapes what staff typed.
 */
declare(strict_types=1);

$pdo = Database::pdo();
WorkProjects::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
ProjectActivity::ensure();
Gallery::ensure();
$sfx = bin2hex(random_bytes(4));
$actor = "staff.gl.$sfx@example.org";
$audited = static function (string $action, int $album) use ($pdo, $actor): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'album:' . $album]);
    return (int) $st->fetchColumn() > 0;
};
$keys = static fn(): array => array_column(Gallery::albums($pdo, false), 'key');

/* ── Albums ── */
ck('gallery: a two-letter title is refused', !Gallery::saveAlbum($pdo, ['title' => 'Hi'], $actor)['ok']);
ck('gallery: an impossible date is refused', !Gallery::saveAlbum($pdo, ['title' => "Album $sfx", 'date' => '2025-02-30'], $actor)['ok']);
ck('gallery: a free-text date is refused', !Gallery::saveAlbum($pdo, ['title' => "Album $sfx", 'date' => 'last June'], $actor)['ok']);
ck('gallery: an unknown initiative is refused', !Gallery::saveAlbum($pdo, ['title' => "Album $sfx", 'initiative' => 'nope-' . $sfx], $actor)['ok']);
$r = Gallery::saveAlbum($pdo, ['title' => "Album <script>alert(1)</script> $sfx", 'blurb' => 'A day out', 'date' => '2025-06-01', 'initiative' => 'org'], $actor);
ck('gallery: a good album is made', $r['ok'] === true && $r['id'] > 0);
$aid = (int) $r['id'];
ck('gallery: …and audited', $audited('album_create', $aid));
ck('gallery: an album with no photos is not shown', !in_array("a$aid", $keys(), true));

/* ── Photos ── */
$add = static fn(string $url, string $alt = 'Volunteers at the table') => Gallery::addPhoto($pdo, $aid, $url, '', $alt, $actor);
ck('gallery: a photo needs a description (alt)', !$add('/Images/x.jpg', '')['ok']);
ck('gallery: …of at least 5 characters', !$add('/Images/x.jpg', 'pic')['ok']);
foreach (['javascript:alert(1)//x.jpg', 'http://example.org/x.jpg', '//evil.example/x.jpg', '/Images/x.svg', 'https://example.org/x.svg', '/Images/a b.jpg', 'data:image/png;base64,AAAA'] as $bad) {
    ck("gallery: refuses the address $bad", !Gallery::urlOk($bad) && !$add($bad)['ok']);
}
foreach (['/Images/x.jpg', '/uploads/2025/a-b.webp', 'https://example.org/p/x.PNG', 'https://res.cloudinary.com/demo/image/upload/v1/x'] as $good) {
    ck("gallery: accepts the address $good", Gallery::urlOk($good));
}
$p = $add('/Images/bootcamp1.png');
ck('gallery: a good photo is added', $p['ok'] === true);
ck('gallery: …and audited', $audited('photo_add', $aid));
ck('gallery: the album now shows', in_array("a$aid", $keys(), true));
$pdo->prepare('UPDATE gallery_photos SET url = ? WHERE id = ?')->execute(['javascript:alert(1)', (int) $p['id']]);
ck('gallery: a bad address already in the table is never shown', !in_array("a$aid", $keys(), true));
$pdo->prepare('UPDATE gallery_photos SET url = ? WHERE id = ?')->execute(['/Images/bootcamp1.png', (int) $p['id']]);

/* The limit. */
$pdo->prepare('UPDATE gallery_photos SET sort = sort WHERE album_id = ?')->execute([$aid]);
$ins = $pdo->prepare('INSERT INTO gallery_photos (album_id, url, caption, alt, sort, added_by, created_at) VALUES (?,?,?,?,?,?,?)');
for ($i = 1; $i < Gallery::PHOTOS_MAX; $i++) $ins->execute([$aid, "/Images/f$i.jpg", '', 'A filler photo', $i, $actor, gmdate('Y-m-d H:i:s')]);
$full = $add('/Images/one-more.jpg');
ck('gallery: a full album takes no more photos', !$full['ok'] && $full['code'] === 'full');
$pdo->prepare("DELETE FROM gallery_photos WHERE album_id = ? AND url LIKE '/Images/f%'")->execute([$aid]);

/* ── Hiding and removing ── */
Gallery::hideAlbum($pdo, $aid, true, $actor);
ck('gallery: a hidden album is not shown', !in_array("a$aid", $keys(), true));
ck('gallery: …and hiding is audited', $audited('album_hide', $aid));
Gallery::hideAlbum($pdo, $aid, false, $actor);
ck('gallery: showing it again brings it back', in_array("a$aid", $keys(), true));
ck('gallery: removing a photo works', Gallery::removePhoto($pdo, (int) $p['id'], $actor)['ok'] === true);
ck('gallery: …is audited', $audited('photo_remove', $aid));
ck('gallery: removing a missing photo says so', Gallery::removePhoto($pdo, (int) $p['id'], $actor)['code'] === 'not_found');
$add('/Images/bootcamp1.png');

/* ── Project albums come only from published records ── */
foreach (Gallery::albums($pdo, false) as $a) {
    if ($a['kind'] !== 'project') continue;
    ck('gallery: project album ' . $a['key'] . ' is a published record', PublicProjects::record($pdo, (int) substr($a['key'], 1)) !== null);
}
$now = gmdate('Y-m-d H:i:s');
$pdo->prepare("INSERT INTO work_projects (title, summary, status, created_by, created_at, updated_at) VALUES (?, 'Unpublished work', 'active', 0, ?, ?)")->execute(["Quiet $sfx", $now, $now]);
$quiet = (int) $pdo->lastInsertId();
ck('gallery: an unpublished project has no album', !in_array("p$quiet", $keys(), true));

/* ── The page ── (tags are stripped on save; a title written straight to the table tests the page's own escaping) */
ck('gallery: tags are stripped from a saved title', !str_contains((string) Gallery::album($pdo, $aid)['title'], '<'));
$pdo->prepare('UPDATE gallery_albums SET title = ? WHERE id = ?')->execute(["Raw </script><script>alert(1)</script> $sfx", $aid]);
$html = render_page(AV_ROOT . '/gallery/index.php');
ck('gallery: the page renders, under the house hero', str_contains($html, 'class="gx-grid"') && str_contains($html, '<header class="ph') && !str_contains($html, 'render_page: threw'));
ck('gallery: …shows the new album', str_contains($html, (string) $sfx));
ck('gallery: …and escapes its title', !str_contains($html, '<script>alert(1)</script>'));
ck('gallery: …does not leak who added a photo', !str_contains($html, $actor));
$mineA = array_values(array_filter(Gallery::albums($pdo), static fn($x) => $x['key'] === "a$aid"))[0] ?? null;
ck('gallery: …each album cover links to the album\'s own page', $mineA !== null && preg_match('~^/gallery/a' . $aid . '-[a-z0-9-]+/$~', $mineA['url']) === 1
    && str_contains($html, 'href="' . htmlspecialchars($mineA['url'], ENT_QUOTES) . '"'));
ck('gallery: …the filters need script, so they start hidden', !preg_match('~<button type="button" class="gx-chip"[^>]*data-gx-filter="[^"]*"(?![^>]*hidden)~', $html));

/* ── An album's own page ── */
$_SERVER['REQUEST_URI'] = $mineA['url'] ?? '/';
$ah = render_page(AV_ROOT . '/gallery/album.php', ['k' => "a$aid"]);
ck('album page: renders with its title, escaped, under the house hero', str_contains($ah, '<header class="ph ph--imgs">') && str_contains($ah, (string) $sfx) && !str_contains($ah, '<script>alert(1)</script>'));
ck('album page: the album data is JSON with < escaped', preg_match('~<script[^>]*id="gx-data"[^>]*>(.*?)</script>~s', $ah, $m) === 1
    && !str_contains($m[1], '<script') && json_decode($m[1], true) !== null);
ck('album page: has the viewer with named controls', str_contains($ah, 'data-gx-dialog') && str_contains($ah, 'aria-label="Next photo"')
    && str_contains($ah, 'aria-label="Previous photo"') && str_contains($ah, 'aria-label="Close the viewer"'));
$tiles = substr_count($ah, '<li class="gx-ph"');
ck('album page: every photograph is laid out at its own shape and can open the viewer at itself', $tiles > 0
    && preg_match_all('~<li class="gx-ph" style="--r:[0-9.]+">~', $ah) === $tiles
    && preg_match_all('~class="gx-tile-open" data-gx-open="a' . $aid . '" data-gx-at="\d+"~', $ah) === $tiles);
$gx = isset($m[1]) ? json_decode($m[1], true) : null;
ck('album page: the viewer data is this album only: its cover and photos, and nothing else', is_array($gx) && count($gx) === 1 && $gx[0]['key'] === "a$aid"
    && ($gx[0]['cover'] ?? '') === '/Images/bootcamp1.png' && count($gx[0]['photos']) === 1 && array_keys($gx[0]['photos'][0]) === ['url', 'caption', 'alt'] && !array_key_exists('id', $gx[0]));
ck('album page: does not leak who added a photo', !str_contains($ah, $actor));
/* The 301 from a short or old address to the one address is checked over HTTP (headers are already sent here). */
$_SERVER['REQUEST_URI'] = '/gallery/a999999/';
ck('album page: an album that is not public is a 404', str_contains(render_page(AV_ROOT . '/gallery/album.php', ['k' => 'a999999']), 'Album not found'));
ck('album page: a malformed key is a 404', Gallery::find($pdo, "a$aid'--") === null && str_contains(render_page(AV_ROOT . '/gallery/album.php', ['k' => '../x']), 'Album not found'));
$_SERVER['REQUEST_URI'] = '/';
