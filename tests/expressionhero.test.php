<?php
/**
 * tests/expressionhero.test.php — the hero of each expression's page (ADR 0084).
 *
 * Pinned: every expression page uses the site's own hero (a full-width photo, the words over it)
 * and nothing else, no layouts and no colours; management staff change its photo, headline and
 * intro in the Studio; an empty field falls back to the default and clearing every field removes
 * the row; setting what is already set changes nothing and logs nothing; every change is audited
 * with its old and new values; a bad photo link, a photo too narrow to stay sharp, or over-long
 * text is refused and changes nothing; and the page draws the photo at the size it is shown.
 */
declare(strict_types=1);

$pdo = Database::pdo();
ExpressionHero::ensure();
$slug = 'career-hub';
$pdo->prepare('DELETE FROM expression_hero WHERE slug = ?')->execute([$slug]);
$staff = 'staff.eh.' . bin2hex(random_bytes(4)) . '@example.org';
$audits = static function (string $action) use ($pdo, $slug): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'expression:' . $slug]);
    return (int) $st->fetchColumn();
};
$all = ExpressionHero::expressions();
$P = $all[$slug];

/* ── One hero, the site's: no layouts, no colours ── */
ck('expressionhero: there are no layouts or colours to choose', !defined('ExpressionHero::LAYOUTS') && !defined('ExpressionHero::ACCENTS') && !defined('ExpressionHero::DEFAULTS'));
$h = ExpressionHero::forPage($pdo, $slug, $P);
ck('expressionhero: with nothing set, the page shows the content defaults', $h['image'] === $P['img'] && $h['headline'] === $P['name'] && $h['intro'] === $P['d'] && $h['custom'] === false
    && array_keys($h) === ['image', 'headline', 'intro', 'custom']);

/* Real photos on disk, to check sharpness: one too narrow for a full-width hero, one wide enough. */
$tag = bin2hex(random_bytes(4));
$dir = AV_ROOT . '/uploads/cms'; if (!is_dir($dir)) @mkdir($dir, 0775, true);
$mk = static function (int $w) use ($dir, $tag): string {
    $im = imagecreatetruecolor($w, (int) round($w * 9 / 16)); imagefill($im, 0, 0, imagecolorallocate($im, 200, 150, 20));
    imagejpeg($im, $dir . "/eh-$tag-$w.jpg", 85); imagedestroy($im);
    return "/uploads/cms/eh-$tag-$w.jpg";
};
$narrow = $mk(ExpressionHero::MIN_WIDTH - 1); $wide = $mk(2000);

/* ── Refusals: each changes nothing and logs nothing ── */
$setA = $audits('expression_hero_set');
ck('expressionhero: an expression with no page here is refused', ExpressionHero::set($pdo, 'africa-gates', ['headline' => 'x'], $staff)['code'] === 'not_found');
ck('expressionhero: …as is a made-up one', ExpressionHero::set($pdo, 'nope-' . bin2hex(random_bytes(2)), ['headline' => 'x'], $staff)['code'] === 'not_found');
foreach (['javascript:alert(1)', '//evil.example/x.jpg', 'http://plain.example/x.jpg', '/x.jpg" onerror="x', 'data:image/png;base64,AAAA',
          "/x.jpg'onerror=alert(1)", '/a\\b.jpg', '/x`y.jpg'] as $bad) {
    ck("expressionhero: a photo link like '$bad' is refused", ExpressionHero::set($pdo, $slug, ['image' => $bad], $staff)['code'] === 'invalid');
}
$small = ExpressionHero::set($pdo, $slug, ['image' => $narrow], $staff);
ck('expressionhero: a photo narrower than ' . ExpressionHero::MIN_WIDTH . ' pixels is refused, so the hero is never blurry', ($small['code'] ?? '') === 'too_small'
    && str_contains((string) $small['error'], (string) (ExpressionHero::MIN_WIDTH - 1)));
ck('expressionhero: the width is read from the file', ExpressionHero::pixelWidth($wide) === 2000 && ExpressionHero::pixelWidth('https://x.example/a.jpg') === null && ExpressionHero::pixelWidth('/uploads/../config.php') === null);
ck('expressionhero: a headline over the limit is refused', ExpressionHero::set($pdo, $slug, ['headline' => str_repeat('a', ExpressionHero::HEADLINE_MAX + 1)], $staff)['code'] === 'invalid');
ck('expressionhero: an intro over the limit is refused', ExpressionHero::set($pdo, $slug, ['intro' => str_repeat('a', ExpressionHero::INTRO_MAX + 1)], $staff)['code'] === 'invalid');
ck('expressionhero: a control character in the headline is refused', ExpressionHero::set($pdo, $slug, ['headline' => "Bell\x07 ring"], $staff)['code'] === 'invalid');
ck('expressionhero: a field that is not text is refused', ExpressionHero::set($pdo, $slug, ['headline' => ['x']], $staff)['code'] === 'invalid');
ck('expressionhero: no refusal stored anything', ExpressionHero::stored($pdo, $slug) === ['image' => '', 'headline' => '', 'intro' => '']);
ck('expressionhero: …nor logged anything', $audits('expression_hero_set') === $setA);

/* ── Setting, idempotence, partial fall-back, audit ── */
$want = ['image' => $wide, 'headline' => "Get  hired,\n stay hired", 'intro' => 'Coaching that ends in a job offer.'];
$r = ExpressionHero::set($pdo, $slug, $want, $staff);
$h = ExpressionHero::forPage($pdo, $slug, $P);
ck('expressionhero: staff set the hero, and the page shows it', $r['ok'] && $h['image'] === $wide && $h['headline'] === 'Get hired, stay hired' && $h['custom'] === true);
ck('expressionhero: the change is audited once', $audits('expression_hero_set') === $setA + 1);
$d = $pdo->prepare("SELECT diff, actor FROM lms_audit WHERE action = 'expression_hero_set' AND target = ? ORDER BY id DESC LIMIT 1");
$d->execute(['expression:' . $slug]); $row = $d->fetch(PDO::FETCH_ASSOC) ?: [];
$diff = json_decode((string) ($row['diff'] ?? ''), true) ?: [];
ck('expressionhero: …with what it was and what it became', ($diff['image'] ?? null) === ['from' => '', 'to' => $wide] && ($diff['headline']['to'] ?? '') === 'Get hired, stay hired');
ck('expressionhero: …and who did it', ($row['actor'] ?? '') === $staff);
$r = ExpressionHero::set($pdo, $slug, $want, $staff);
ck('expressionhero: setting the same hero again changes nothing and logs nothing', !empty($r['unchanged']) && $audits('expression_hero_set') === $setA + 1);

/* ── The page draws the photo at the size it is shown: sharp on a high-density laptop, small on a phone ── */
$draw = static function () use ($slug): string {
    $PROJECT_SLUG = $slug;
    ob_start();
    try { require AV_ROOT . '/projects/_detail.php'; } finally { $html = (string) ob_get_clean(); }
    return $html;
};
$pic = ExpressionHero::picture($wide);
ck('expressionhero: an upload is offered from 640 to 2560 wide', str_contains($pic['srcset'], 'w=640&') && str_contains($pic['srcset'], 'w=2560&') && str_contains($pic['srcset'], '2560w')
    && str_starts_with($pic['src'], '/thumb.php?w=1920&'));
ck('expressionhero: the ladder reaches high-density widths', in_array(2560, Thumbs::WIDTHS, true) && in_array(1920, Thumbs::WIDTHS, true));
$html = $draw();
ck('expressionhero: the page draws the site\'s hero, nothing else', str_contains($html, '<header class="avpj-hero">') && !str_contains($html, 'avpj-hero--') && !str_contains($html, 'avpj-acc--') && !str_contains($html, 'avpj-hero-fig'));
ck('expressionhero: …its photo with a srcset for every screen', str_contains($html, 'class="avpj-hero-img" src="' . e($pic['src']) . '" srcset="' . e($pic['srcset']) . '" sizes="100vw"'));
ck('expressionhero: …and preloads that same set', str_contains($html, 'imagesrcset="' . e($pic['srcset']) . '" imagesizes="100vw"'));
ck('expressionhero: …and the headline staff set', str_contains($html, '<h1>Get hired, stay hired</h1>'));

$r = ExpressionHero::set($pdo, $slug, ['image' => 'https://images.example.org/ch.jpg'], $staff);
$h = ExpressionHero::forPage($pdo, $slug, $P);
ck('expressionhero: an https:// photo is allowed', $r['ok'] && $h['image'] === 'https://images.example.org/ch.jpg');
ck('expressionhero: a field left empty falls back to its default', $h['headline'] === $P['name'] && $h['intro'] === $P['d']);

$html = $draw();
ck('expressionhero: a photo on another host is drawn as it is', str_contains($html, 'class="avpj-hero-img" src="https://images.example.org/ch.jpg" alt='));
ck('expressionhero: …and shared as the page\'s picture', str_contains($html, '<meta property="og:image" content="https://images.example.org/ch.jpg"'));

/* ── Reset: clearing every field removes the row ── */
$resetA = $audits('expression_hero_reset');
$r = ExpressionHero::set($pdo, $slug, [], $staff);
$n = $pdo->prepare('SELECT COUNT(*) FROM expression_hero WHERE slug = ?'); $n->execute([$slug]);
ck('expressionhero: clearing every field puts the default back and removes the row', $r['ok'] && !empty($r['reset']) && (int) $n->fetchColumn() === 0 && ExpressionHero::forPage($pdo, $slug, $P)['custom'] === false);
ck('expressionhero: …audited as a reset', $audits('expression_hero_reset') === $resetA + 1);
$html = $draw();
ck('expressionhero: the page draws its default photo again', str_contains($html, 'src="' . e(ExpressionHero::picture($P['img'])['src']) . '"'));
ck('expressionhero: the headline is the expression\'s name by default', str_contains($html, '<h1>' . e($P['name']) . '</h1>'));

/* ── Styles: the layout and colour styles are gone ── */
$read = static fn(string $f): string => (string) file_get_contents(AV_ROOT . '/' . $f);
$css = $read('assets/site/avpj.css'); $tok = $read('assets/site/av-tokens.css');
ck('expressionhero: no layout or colour styles are left', !preg_match('/avpj-hero--(split|panel|photo)|avpj-acc--|--av-acc-/', $css . $tok));

/* ── The Studio: management only, through the domain class ── */
$api = $read('admin/api.php');
ck('expressionhero: expression_hero_save is management-only', (bool) preg_match("~managementOnly = \[[^\]]*'expression_hero_save'~s", $api));
ck('expressionhero: …and so is the list', (bool) preg_match("~managementOnly = \[[^\]]*'expression_heroes'~s", $api));
ck('expressionhero: the action is POST and goes through ExpressionHero::set', (bool) preg_match("~case 'expression_hero_save':.{0,120}POST required.{0,200}ExpressionHero::set\(~s", $api));
$app = $read('admin/app.js');
ck('expressionhero: the Studio offers Change hero, Save hero and Reset hero to default', str_contains($app, '>Change hero<') && str_contains($app, '>Save hero<') && str_contains($app, '>Reset hero to default<'));
ck('expressionhero: …asks before resetting', str_contains($app, "ask('Put back the default hero?'"));
ck('expressionhero: …checks the photo is wide enough before uploading it', (bool) preg_match('~probe\.naturalWidth < eh\.min_width\) \{ toast\(.{0,200}return; \}\s*ehUpload\(uf, file\)~s', $app));
ck('expressionhero: …and uploads it with the Studio\'s upload', (bool) preg_match('~function ehUpload\(uf, file\) \{.{0,100}uploadFile\(file\).{0,300}uf\.elements\.image\.value = r\.data\.url~s', $app));
ck('expressionhero: …shows a small copy in the list, and warns of a soft photo', str_contains($app, 'escapeHtml(x.thumb || sh.image)') && str_contains($app, 'x.width < eh.min_width'));
ck('expressionhero: …and offers no layout or colour', !str_contains($app, 'name="layout"') && !str_contains($app, 'name="accent"'));
ck('expressionhero: the list loads with Project records', str_contains($app, "show('records'); loadRecords(); loadHeroes();"));

/* ── Each expression's own photo: committed, sharp, and the right subject ── */
$all = avpj_projects();
$want = ['sts' => 'art-sts', 'kap' => 'art-kap', 'techhome' => 'art-techhome', 'mediapro' => 'art-mediapro', 'africa-gates' => 'art-africa-gates', 'bec' => 'art-bec', 'career-hub' => 'art-career-hub'];
foreach ($want as $s => $f) {
    $img = (string) ($all[$s]['img'] ?? '');
    ck("expressionhero: $s defaults to its own committed cover art", (bool) preg_match('~^/assets/img/expressions/' . $f . '-(1920|2560)\.webp$~', $img));
    ck("expressionhero: …which is at least " . ExpressionHero::MIN_WIDTH . ' pixels wide', (ExpressionHero::pixelWidth($img) ?? 0) >= ExpressionHero::MIN_WIDTH);
    ck("expressionhero: …and is described", avpj_img_alt($img) !== '');
}
ck('expressionhero: the hero and the cards use the same art', count(array_filter($all, static fn (array $p): bool => $p['img'] !== $p['art'])) === 0);
ck('expressionhero: the music photo is filed under Street-To-Stardom, not MediaPro', !is_file(AV_ROOT . '/assets/img/expressions/mediapro-1920.webp') && is_file(AV_ROOT . '/assets/img/expressions/sts-music-1920.webp'));
$rs = Thumbs::rungs('/assets/img/expressions/sts-2560.webp');
ck('expressionhero: a committed photo lists its widths, narrowest first', array_values($rs) === [640, 960, 1280, 1920, 2560]);
ck('expressionhero: …the hero takes the 1920 copy', Thumbs::url('/assets/img/expressions/sts-2560.webp', 1920) === '/assets/img/expressions/sts-1920.webp');
ck('expressionhero: …a card asking for less gets the narrowest that is wide enough', Thumbs::url('/assets/img/expressions/sts-2560.webp', 700) === '/assets/img/expressions/sts-960.webp');
ck('expressionhero: …and its srcset labels each copy with its true width', Thumbs::srcset('/assets/img/expressions/sts-2560.webp', [320]) === '/assets/img/expressions/sts-640.webp 640w');
ck('expressionhero: …a name that is not a set is left alone', Thumbs::rungs('/assets/img/expressions/../sts-2560.webp') === [] && Thumbs::url('/assets/img/expressions/none-2560.webp', 640) === '/assets/img/expressions/none-2560.webp');
$pic = ExpressionHero::picture('/assets/img/expressions/sts-2560.webp');
ck('expressionhero: the STS hero draws a sharp srcset up to 2560', $pic['src'] === '/assets/img/expressions/sts-1920.webp' && str_contains($pic['srcset'], 'sts-2560.webp 2560w'));
$pic = ExpressionHero::picture('/assets/img/expressions/art-kap-1920.webp');
ck('expressionhero: a set that stops at 1920 never offers a width it does not have', $pic['src'] === '/assets/img/expressions/art-kap-1920.webp' && !str_contains($pic['srcset'], '2560'));
$home = $read('index.html'); $list = $read('expressions/index.html');   /* the hub moved to /expressions/ (ADR 0079) */
ck('expressionhero: the photos the heroes gave up still show in the /expressions/ gallery', str_contains($list, 'sts-music-960.webp') && str_contains($list, 'expressions/kap-960.webp"') && avpj_img_alt('/assets/img/expressions/kap-1920.webp') !== '');
$C = (array) require AV_ROOT . '/lib/projects_content.php';
foreach ($C as $s => $p) {
    $h = preg_quote((string) $p['href'], '~');
    ck("expressionhero: $s has a cover illustration in every card width", isset($p['art']) && $p['art'] === "/assets/img/expressions/art-$s-1920.webp"
        && array_values(Thumbs::rungs($p['art'])) === [640, 960, 1280, 1920]);
    ck("expressionhero: the home page's $s card shows its own cover", (bool) preg_match('~href="' . $h . '"[^>]*><img src="/assets/img/expressions/art-' . $s . '-960\.webp" srcset="[^"]*art-' . $s . '-1920\.webp 1920w"~', $home));
    ck("expressionhero: …and so does its card on /expressions/", (bool) preg_match('~href="' . $h . '"[^>]*>\s*<div class="avpj-prog-img"><img src="/assets/img/expressions/art-' . $s . '-960\.webp" srcset=~', $list));
}
$inits = PublicProjects::initiatives();
ck('expressionhero: the partners page draws each initiative card from its cover', $inits['sts']['art'] === '/assets/img/expressions/art-sts-1920.webp' && $inits['org']['art'] !== '');
ck('expressionhero: the cultural-dance photo no longer stands for Street-To-Stardom', !preg_match('~culture1\.png[^<]*<div class="avh-feature-cap"><div class="avh-tag">[^<]*</div><b>Street-To-Stardom~', $home) && !preg_match('~culture1\.png[^>]*><figcaption><span>Street-To-Stardom~', $list));

/* ── Tidy ── */
foreach ([$narrow, $wide] as $f) @unlink(AV_ROOT . $f);
$pdo->prepare('DELETE FROM expression_hero WHERE slug = ?')->execute([$slug]);
