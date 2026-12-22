<?php
/**
 * tests/coicharter.test.php — the COI welcome and the circle board (ADR 0098).
 *
 * Pinned: the welcome holds all ten reasons, and every one names how the
 * circle makes it real and links to a place that exists; it opens by itself
 * only for someone in (or asking to join) a circle who has not committed;
 * committing is the member's own act, once; the circle board is seen and used
 * only by the circle's active members and its Lead; nobody answers their own
 * post; only the author or the Lead takes one down; staff have no screen.
 */
declare(strict_types=1);

$pdo = Database::pdo();
Circles::ensure(); CoiCharter::ensure(); CircleBoard::ensure();
$sfx = bin2hex(random_bytes(4));
$now = gmdate('Y-m-d H:i:s');
$mk = static function (string $name, string $status = 'active') use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'','member',?,?)")
        ->execute(["$name $sfx", strtolower($name) . ".$sfx@afrovanguard.org.ng", $status, gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$circle = static function (int $lead, string $name) use ($pdo, $now): int {
    $pdo->prepare("INSERT INTO circles (name, lead_id, level, segment, status, created_at) VALUES (?,?,'O','org','open',?)")->execute([$name, $lead, $now]);
    return (int) $pdo->lastInsertId();
};
$join = static function (int $cid, int $uid, string $status = 'active') use ($pdo, $now): void {
    $pdo->prepare('INSERT INTO circle_members (circle_id, user_id, status, created_at, joined_at) VALUES (?,?,?,?,?)')->execute([$cid, $uid, $status, $now, $now]);
};

/* ── The content: ten reasons, each made real somewhere that exists ── */
$reasons = [];
foreach (CoiCharter::THEMES as [, , $list]) foreach ($list as $r) $reasons[] = $r;
ck('charter: ten reasons in three themes, each with what it means, how the circle makes it real, and where', count(CoiCharter::THEMES) === 3 && count($reasons) === 10
    && count(array_filter($reasons, static fn($r) => count($r) === 5 && trim($r[3]) !== '' && trim($r[4]) !== '')) === 10);
$ids = '';
foreach (array_merge([AV_ROOT . '/coi/_hub.php'], glob(AV_ROOT . '/portal/views/*.php')) as $f) $ids .= (string) file_get_contents($f);
$views = array_keys(PortalNav::SECTIONS);
$bad = [];
foreach ($reasons as [$title, , , , $href]) {
    if (str_starts_with($href, '#')) {
        $frag = substr($href, 1);
        if (!str_contains($ids, 'id="' . $frag . '"') && !in_array($frag, $views, true)) $bad[] = "$title → $href";
    } else {
        [$path, $frag] = array_pad(explode('#', $href, 2), 2, '');
        $file = AV_ROOT . rtrim($path, '/') . '/index.php';
        if (!is_file($file) || ($frag !== '' && !str_contains((string) file_get_contents($file), 'id="' . $frag . '"'))) $bad[] = "$title → $href";
    }
}
ck('charter: every reason links to a place that exists (a portal view, a section, or a page)', $bad === [], implode('; ', $bad));
ck('charter: the board backs the three reasons that need it', count(array_filter($reasons, static fn($r) => $r[4] === '#circle-board')) === 3
    && array_values(array_map(static fn($k) => $k[3], CircleBoard::KINDS)) === ['Communal resilience', 'Opportunity multiplication', 'Collective intelligence']);
ck('charter: a circle is its Lead plus its seats', CoiCharter::lives() === Circles::size() + 1);
ck('charter: five things it is earned through, and the motto', count(CoiCharter::EARNED_BY) === 5 && str_contains(strtolower(CoiCharter::MOTTO), 'six lives') === (CoiCharter::lives() === 6));

/* ── Who sees the welcome, and committing ── */
$lead = $mk('Lead'); $ada = $mk('Ada'); $bola = $mk('Bola'); $chi = $mk('Chi'); $dan = $mk('Dan'); $off = $mk('Off', 'suspended');
$lead2 = $mk('Lead2'); $eve = $mk('Eve');
$c1 = $circle($lead, "Board Circle $sfx"); $c2 = $circle($lead2, "Other Circle $sfx");
ck('welcome: not for someone with no circle', !CoiCharter::needsWelcome($dan));
$join($c1, $ada); $join($c1, $bola); $join($c1, $chi, 'pending'); $join($c2, $eve);
ck('welcome: opens by itself for a member and for someone asking to join', CoiCharter::needsWelcome($ada) && CoiCharter::needsWelcome($chi));
$r = CoiCharter::accept($ada);
ck('welcome: committing is recorded, and the welcome stops opening by itself', $r['ok'] && CoiCharter::acceptedAt($ada) !== null && !CoiCharter::needsWelcome($ada) && CoiCharter::needsWelcome($bola));
$pdo->prepare("UPDATE coi_charter_accepts SET accepted_at = '2026-01-02 03:04:05' WHERE user_id = ?")->execute([$ada]);
$again = CoiCharter::accept($ada);
ck('welcome: committing again changes nothing', $again['ok'] && $again['accepted_at'] === '2026-01-02 03:04:05' && CoiCharter::acceptedAt($ada) === '2026-01-02 03:04:05' && (int) $pdo->query("SELECT COUNT(*) FROM coi_charter_accepts WHERE user_id = $ada")->fetchColumn() === 1);
ck('welcome: a member who is not active cannot commit', !CoiCharter::accept($off)['ok'] && CoiCharter::acceptedAt($off) === null);
ck('welcome: nobody signed in cannot commit', !CoiCharter::accept(0)['ok']);
$pdo->prepare('UPDATE coi_charter_accepts SET version = 0 WHERE user_id = ?')->execute([$ada]);
ck('welcome: a new version of the principle asks again', CoiCharter::acceptedAt($ada) === null && CoiCharter::needsWelcome($ada));
CoiCharter::accept($ada);
ck('welcome: committing to the new version replaces the old', (int) $pdo->query("SELECT version FROM coi_charter_accepts WHERE user_id = $ada")->fetchColumn() === CoiCharter::VERSION);

$ep = (string) file_get_contents(AV_ROOT . '/portal/coi-welcome.php');
ck('welcome endpoint: signed in, POST, same-origin with CSRF and a rate limit, and only ever the session\'s own record', str_contains($ep, "LmsAuth::user()") && str_contains($ep, "'POST'") && str_contains($ep, 'av_require_write($uid')
    && str_contains($ep, 'CoiCharter::accept($uid)') && !preg_match('/\$_(POST|GET|REQUEST)\[.(user|uid|id)/', $ep));

/* The dialog itself. */
$u = $pdo->query("SELECT * FROM lms_users WHERE id = $bola")->fetch(PDO::FETCH_ASSOC);
ob_start(); require AV_ROOT . '/portal/_coi-welcome.php'; $html = (string) ob_get_clean();
$all = true; foreach ($reasons as [$title, , , $how]) $all = $all && str_contains($html, htmlspecialchars($title, ENT_QUOTES)) && str_contains($html, htmlspecialchars($how, ENT_QUOTES));
ck('welcome dialog: all ten reasons with how, three pages, the comparison and the commitment button', $all && substr_count($html, 'data-cw-page=') === 3
    && substr_count($html, '<tr><td>') === count(CoiCharter::COMPARE) && str_contains($html, 'data-cw-accept') && str_contains($html, 'data-auto'));
$u = $pdo->query("SELECT * FROM lms_users WHERE id = $ada")->fetch(PDO::FETCH_ASSOC);
ob_start(); require AV_ROOT . '/portal/_coi-welcome.php'; $html2 = (string) ob_get_clean();
ck('welcome dialog: once committed, it does not open by itself and shows the date instead of the button', !str_contains($html2, 'data-auto') && !str_contains($html2, 'data-cw-accept') && str_contains($html2, 'You committed to your circle on'));
$css = (string) file_get_contents(AV_ROOT . '/portal/coi-welcome.css');
ck('welcome dialog: the stylesheet never hides a page unless the script runs', !preg_match('/(^|\})\s*\.cw-page[^{]*\{[^}]*display:\s*none/', $css) && str_contains($css, '.cw.cw-js .cw-page:not(.on)'));
$js = (string) file_get_contents(AV_ROOT . '/portal/coi-welcome.js');
ck('welcome script: sends the CSRF token, waits for the year-end letter, and keeps "later" for the day', str_contains($js, "'X-CSRF-Token'") && str_contains($js, "getElementById('ylLetter')") && str_contains($js, 'localStorage'));
$idx = (string) file_get_contents(AV_ROOT . '/portal/index.php');
ck('welcome: the portal includes it, its styles and its script', str_contains($idx, "_coi-welcome.php") && str_contains($idx, "/portal/coi-welcome.css") && str_contains($idx, "/portal/coi-welcome.js"));
ck('welcome: the acceptance and placement emails point to it', substr_count((string) file_get_contents(AV_ROOT . '/lib/Circles.php'), 'CoiCharter::emailLine()') === 2);

/* ── The circle board ── */
$told = [];
CircleBoard::$notify = static function (int $a, int $f, string $k) use (&$told): void { $told[] = [$a, $f, $k]; };
ck('board: someone in no circle has no board', !CircleBoard::list($dan)['ok'] && !CircleBoard::post($dan, 0, 'lesson', 'Hello there')['ok']);
ck('board: someone still asking to join has no board yet', !CircleBoard::list($chi)['ok'] && !CircleBoard::post($chi, 0, 'lesson', 'Hello there')['ok']);
ck('board: no posting to a circle you are not in', !CircleBoard::post($ada, $c2, 'lesson', 'Into the other circle')['ok']);
ck('board: a post needs a kind and a few words, and has a limit', !CircleBoard::post($ada, 0, 'gossip', 'Some words here')['ok'] && !CircleBoard::post($ada, 0, 'lesson', ' a ')['ok']
    && !CircleBoard::post($ada, 0, 'lesson', str_repeat('x', CircleBoard::MAX + 1))['ok']);
$p1 = CircleBoard::post($ada, 0, 'support', 'My exam is on Friday and I am behind. Any study tips?');
$p2 = CircleBoard::post($bola, 0, 'opportunity', 'A fellowship is open until March.');
ck('board: a member posts to their own circle', $p1['ok'] && $p2['ok'] && (int) $pdo->query("SELECT circle_id FROM circle_posts WHERE id = {$p1['id']}")->fetchColumn() === $c1);
$l = CircleBoard::list($bola);
ck('board: the circle sees its posts, newest first, with who wrote them', $l['ok'] && $l['circle_id'] === $c1 && count($l['posts']) === 2 && $l['posts'][0]['id'] === $p2['id'] && $l['posts'][1]['name'] === "Ada $sfx");
ck('board: the Lead sees it too', CircleBoard::list($lead)['ok'] && count(CircleBoard::list($lead)['posts']) === 2);
$other = CircleBoard::list($eve);
ck('board: another circle never sees it', $other['ok'] && $other['circle_id'] === $c2 && $other['posts'] === []);
ck('board: another circle cannot answer or take down a post', !CircleBoard::answer($eve, $p1['id'])['ok'] && !CircleBoard::remove($eve, $p1['id'])['ok'] && !CircleBoard::remove($lead2, $p1['id'])['ok']);
ck('board: nobody answers their own post', !CircleBoard::answer($ada, $p1['id'])['ok'] && $told === []);
$a1 = CircleBoard::answer($bola, $p1['id']); $a2 = CircleBoard::answer($bola, $p1['id']);
ck('board: "I can help" is recorded once and the author is told once', $a1['ok'] && $a2['ok'] && $told === [[$ada, $bola, 'support']]
    && (int) $pdo->query("SELECT COUNT(*) FROM circle_post_answers WHERE post_id = {$p1['id']}")->fetchColumn() === 1);
$mine = CircleBoard::list($ada)['posts'][1];
ck('board: the author sees who answered, and can take it down', $mine['mine'] && $mine['answers'] === ["Bola $sfx"] && $mine['can_remove']);
ck('board: another member cannot take down someone else\'s post', !CircleBoard::remove($bola, $p1['id'])['ok'] && !CircleBoard::list($bola)['posts'][1]['can_remove']);
ck('board: the Lead can take down any post in their circle', CircleBoard::remove($lead, $p2['id'])['ok'] && count(CircleBoard::list($bola)['posts']) === 1);
ck('board: a post taken down cannot be answered', !CircleBoard::answer($ada, $p2['id'])['ok']);
ck('board: the author takes their own down', CircleBoard::remove($ada, $p1['id'])['ok'] && CircleBoard::list($ada)['posts'] === []);
$p3 = CircleBoard::post($bola, 0, 'lesson', 'Write the commitment down where you will see it.');
$pdo->prepare("UPDATE circle_members SET status = 'left' WHERE circle_id = ? AND user_id = ?")->execute([$c1, $bola]);
ck('board: a member who leaves loses the board at once', !CircleBoard::list($bola)['ok'] && !CircleBoard::post($bola, 0, 'lesson', 'Still here?')['ok'] && !CircleBoard::remove($bola, $p3['id'])['ok']);
CircleBoard::$notify = null;

$bep = (string) file_get_contents(AV_ROOT . '/portal/circle-board.php');
ck('board endpoint: writes are POST, same-origin with CSRF and a rate limit; who it is comes from the session', str_contains($bep, "'POST'") && str_contains($bep, 'av_require_write($uid')
    && !preg_match('/\$b\[.(user|uid|circle)/', $bep) && str_contains($bep, 'CircleBoard::post($uid, 0,'));
$bjs = (string) file_get_contents(AV_ROOT . '/portal/circle-board.js');
ck('board script: sends the CSRF token and writes posts as text, never HTML', str_contains($bjs, "'X-CSRF-Token'") && !str_contains($bjs, 'innerHTML') && !str_contains($bjs, 'insertAdjacentHTML'));
$staff = '';
foreach (['admin/api.php', 'admin/app.js', 'admin/index.php'] as $f) $staff .= (string) file_get_contents(AV_ROOT . '/' . $f);
ck('board: staff have no screen for it (what is shared in the circle stays there)', !str_contains($staff, 'circle_posts') && !str_contains($staff, 'CircleBoard'));
ck('board: the hub draws it only for someone in a circle, linked to raising a concern', str_contains((string) file_get_contents(AV_ROOT . '/coi/_hub.php'), "CircleBoard::circleFor((int) \$u['id']) > 0") && str_contains((string) file_get_contents(AV_ROOT . '/coi/_hub.php'), 'href="#concern"'));
