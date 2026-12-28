<?php
/**
 * tests/coiportal.test.php — the portal's Circle of Influence page (portal/views/mentorship.php).
 *
 * ── WHAT IS WORTH PINNING HERE ──────────────────────────────────────────────
 *   • A mentor request is answered on the page: Circles::waiting lists each one
 *     (who, their note) so the page can show Accept and Decline. It used to be a
 *     count and a link to the mentor portal, which shows "Become a mentor" to a
 *     member who has no mentor profile: a dead end.
 *   • Only the mentor asked can answer it (Mentorship::respond).
 *   • Cycles of Influence is drawn inside this page, not as a second menu entry.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

/* These checks are about circles for one level, exactly (ADR 0132 lets one also take the levels below; circleform tests that). */
AvRules::save(['circles.reach_below' => '0'], 'test');

$db = Database::pdo();
Circles::ensure(); Mentorship::ensure();
$sfx = random_int(100000, 899999);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$mk = function (string $n) use ($db, $dom, $sfx): int {
    $db->prepare('INSERT INTO lms_users (name,email,password_hash) VALUES (?,?,?)')->execute([$n, strtolower($n) . $sfx . '@' . $dom, 'x']);
    return (int) $db->lastInsertId();
};
$mentor = $mk('Mentor'); $mentee = $mk('Mentee'); $other = $mk('Other');
Mentorship::becomeMentor($mentor, ['headline' => 'Guide', 'focus' => '', 'bio' => '', 'capacity' => 3, 'accepting' => true]);
$rq = Mentorship::request($mentee, $mentor, 'Please mentor me');
ck('setup: the request is made', !empty($rq['ok']));

$w = Circles::waiting($mentor);
ck('waiting: a mentor request is listed with who asked and their note', count($w['to_answer']['mentor']) === 1
   && $w['to_answer']['mentor'][0]['id'] === (int) $rq['id'] && $w['to_answer']['mentor'][0]['name'] === 'Mentee'
   && $w['to_answer']['mentor'][0]['message'] === 'Please mentor me');
ck('waiting: the total counts it', $w['total'] === 1);
ck('waiting: the member who asked sees it as theirs, not to answer', Circles::waiting($mentee)['to_answer']['mentor'] === []
   && array_column(Circles::waiting($mentee)['asked']['mentor'], 'name') === ['Mentor']);
ck('waiting: somebody else sees nothing', Circles::waiting($other)['to_answer']['mentor'] === [] && Circles::waiting($other)['total'] === 0);

ck('refused: somebody else cannot answer it', empty(Mentorship::respond($other, (int) $rq['id'], true)['ok']));
ck('refused: the member who asked cannot accept their own request', empty(Mentorship::respond($mentee, (int) $rq['id'], true)['ok']));
ck('the mentor accepts it', !empty(Mentorship::respond($mentor, (int) $rq['id'], true)['ok']));
ck('then it is no longer waiting', Circles::waiting($mentor)['to_answer']['mentor'] === []);

$mv = (string) file_get_contents(AV_ROOT . '/portal/views/mentorship.php');
ck('page: Accept and Decline for a mentor request, nothing sent to the mentor portal to answer', str_contains($mv, 'data-mentor-respond') && !str_contains($mv, '?v=requests'));
ck('page: the title matches the menu', str_contains($mv, '<h1 id="coiH">Circle of Influence</h1>') && PortalNav::SECTIONS['mentorship']['label'] === 'Circle of Influence');
ck('page: cycles are drawn inside it, for members', str_contains($mv, "if (\$isOrg) require __DIR__ . '/cycles.php'") && str_contains((string) file_get_contents(AV_ROOT . '/portal/views/cycles.php'), 'id="coiCycles"'));

$org = ['org' => true];
ck('nav: cycles is not a menu entry of its own', !in_array('cycles', array_merge(...array_map(static fn($g) => array_column($g, 0), array_values(PortalNav::groups($org)))), true));
ck('nav: cycles is not a view of its own, and not a shortcut', !in_array('cycles', PortalNav::views($org), true) && !in_array('cycles', PortalNav::shortcuts($org, ['cycles']), true));
ck('nav: #cycles still opens the COI page at the section', str_contains((string) file_get_contents(AV_ROOT . '/portal/avp.js'), "cycles: 'mentorship'")
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/avp.js'), "var SUB = { cycles: 'coiCycles' }"));

/* ── /coi/ lives in the portal now (ADR 0095) ─────────────────────────── */
$actAs = function (?int $id) use ($db): void {
    $r = new ReflectionClass('LmsAuth');
    $u = null;
    if ($id !== null) { $st = $db->prepare('SELECT * FROM lms_users WHERE id = ?'); $st->execute([$id]); $u = $st->fetch(PDO::FETCH_ASSOC) ?: null; }
    $r->setStaticPropertyValue('checked', true);
    $r->setStaticPropertyValue('cache', $u);
};
$coiSrc = (string) file_get_contents(AV_ROOT . '/coi/index.php');
ck('coi: /coi/ sends a signed-in member to the portal view', str_contains($coiSrc, "header('Location: /portal/?v=coi', true, 302)")
   && strpos($coiSrc, 'if (!$u)') < strpos($coiSrc, 'Location: /portal/?v=coi'));
$actAs($mentee);
$red = render_page(AV_ROOT . '/coi/index.php');
ck('coi: signed in, /coi/ draws no page of its own, only the way on', str_contains($red, 'href="/portal/?v=coi"') && !str_contains($red, 'data-coi-hub') && !str_contains($red, 'Your mentors'));
$actAs(null);
ck('coi: a visitor still gets the getting-started guide', str_contains(render_page(AV_ROOT . '/coi/index.php'), 'Getting started in your Circle of Influence'));

$actAs($mentee);
$hub = render_page(AV_ROOT . '/coi/_hub.php');
ck('hub: one scoped root, the four panels, hidden until a tab shows them', substr_count($hub, 'data-coi-hub') === 1
   && substr_count($hub, 'class="coi-panel"') === 3 && substr_count($hub, 'role="tabpanel"') === 3 && !str_contains($hub, 'id="coi-lead"'));
ck('hub: the old /coi/ anchors are still there to land on', str_contains($hub, 'id="my-circle"') && str_contains($hub, 'id="find-a-circle"') && str_contains($hub, 'id="become"'));
ck('hub: no link sends a member back to /coi/ itself', !preg_match('~href="/coi/(#[^"]*)?"~', $hub));
$db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$mentor]);
$actAs($mentor);
ck('hub: an approved mentor gets the Leading panel', str_contains(render_page(AV_ROOT . '/coi/_hub.php'), 'id="coi-lead"'));
$actAs(null);
ck('hub: nobody signed in, nothing drawn', trim(render_page(AV_ROOT . '/coi/_hub.php')) === '');

$js = (string) file_get_contents(AV_ROOT . '/coi/coi.js');
$listeners = preg_match_all("~document\.addEventListener\('(click|submit|change)', function \(e\) \{\n    if \(!inHub\(e\)\) return;~", $js);
ck('hub js: every document listener ignores the rest of the portal', $listeners === substr_count($js, 'document.addEventListener(') && $listeners > 5
   && str_contains($js, "closest('[data-coi-hub]')"));
$mv2 = (string) file_get_contents(AV_ROOT . '/portal/views/mentorship.php');
ck('view: the hub is drawn in a closure, so its names never meet the shell\'s', str_contains($mv2, "(static function (array \$u): array { require AV_ROOT . '/coi/_hub.php';"));
ck('view: tabs, with Overview first and a panel for each', str_contains($mv2, 'role="tablist"') && str_contains($mv2, "\$coiTabs  = array_merge(['overview'], \$coiHub['tabs'])")
   && str_contains($mv2, 'id="coi-overview" role="tabpanel"') && str_contains($mv2, "/portal/coi-tabs.js") && str_contains($mv2, "/coi/coi.js"));
ck('view: no link out to /coi/ for what is on this page now', !preg_match('~href="/coi/#~', $mv2));
ck('view: the hub styles load with the portal', str_contains((string) file_get_contents(AV_ROOT . '/portal/index.php'), "'/coi/coi.css'"));
$avp = (string) file_get_contents(AV_ROOT . '/portal/avp.js');
ck('portal js: an anchor inside a view opens that view', str_contains($avp, "var host = el && el.closest && el.closest('.pview[data-view]');") && str_contains($avp, "if (host) { name = host.getAttribute('data-view'); inner = el; }"));
ck('portal js: ?v=coi opens the Circle of Influence', str_contains($avp, "{ coi: 'mentorship' }[new URLSearchParams(location.search).get('v') || '']"));
ck('portal js: visits record the view, not an anchor inside it (visit.php refuses unknown names)', str_contains($avp, "window.avpSection = inner && !SUB[asked] ? name : asked;")
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/visits.js'), 'note(d.section || d.asked || d.view)'));
$tabs = (string) file_get_contents(AV_ROOT . '/portal/coi-tabs.js');
ck('tabs js: the panel holding the asked-for anchor is shown', str_contains($tabs, "el.closest('#view-mentorship [role=\"tabpanel\"]')") && str_contains($tabs, "if (d.view !== 'mentorship') return;"));

$tv = (string) file_get_contents(AV_ROOT . '/portal/views/today.php');
ck('today: Needs you (the Today list) comes before Your growth', ($n = strpos($tv, 'id="hvTodayH"')) !== false && $n < strpos($tv, 'id="hvGrowH"'));
ck('today: no row of quick links repeating the menu', !str_contains($tv, 'hv-quick'));
