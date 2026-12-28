<?php
/**
 * tests/coiflow.test.php — P47: a newcomer can find a circle.
 *
 * The owner: "There's no proper COI onboarding. The COI circles cannot be
 * found, the page is confusing." What was wrong:
 *   - the onboarding's "Find a circle" went to /coi/#find, an anchor that did
 *     not exist, so it never reached the circles;
 *   - with no circle at their level, a member read "Check back soon" and
 *     nothing else, though staff already place waiting members;
 *   - a visitor not signed in hit a sign-in wall at /coi/;
 *   - no menu linked the Circle of Influence;
 *   - the sidebar's "standard" described the old mentor pairs (a session every
 *     two weeks), against the weekly circle session on the guide.
 *
 * Run via tests/run.php (provides ck() and render_page()).
 */
declare(strict_types=1);

/* These checks are about circles for one level, exactly (ADR 0132 lets one also take the levels below; circleform tests that). */
AvRules::save(['circles.reach_below' => '0'], 'test');
AvRules::save(['circles.generational' => '0'], 'test');   // this file proves the model where members open and ask (ADR 0132); generational.test.php proves ADR 0141

$db = Database::pdo();
Circles::ensure();
$page = (string) file_get_contents(AV_ROOT . '/coi/_hub.php');   // /coi/ now lives in the portal (ADR 0095)

/* ── Every onboarding link lands somewhere real ─────────────────────────── */
$plan = CoiOnboarding::forMember(0);
$bad = [];
foreach ($plan['steps'] as $s) {
    [$path, $frag] = array_pad(explode('#', $s['url'], 2), 2, '');
    if ($path === '/coi/' && $frag !== '' && !str_contains($page, 'id="' . $frag . '"')) $bad[] = $s['key'] . ' → #' . $frag;
}
ck('coi flow: each step\'s button goes to an anchor that exists on /coi/', $bad === [] && count($plan['steps']) === count(CoiOnboarding::STEPS));
ck('coi flow: "Find a circle" goes to the circles', (array_column($plan['steps'], 'url', 'key')['circle'] ?? '') === '/coi/#find-a-circle');

/* ── Circles at other levels are shown, not joinable ────────────────────── */
$sfx = random_int(100000, 999999);
$mk = function (string $name, string $level, string $email) use ($db): int {
    $db->prepare('INSERT INTO lms_users (name, email, password_hash, status, email_verified) VALUES (?,?,?,?,1)')->execute([$name, $email, 'x', 'active']);
    $id = (int) $db->lastInsertId();
    Levels::set($id, $level, 'test');
    return $id;
};
$me   = $mk('Flow Me', 'O', "flow.me.$sfx@example.com");
$lead = $mk('Flow Lead', 'C', "flow.lead.$sfx@example.com");
$circle = function (string $name, string $level, string $segment, string $status = 'open', int $leadId = 0) use ($db, $lead): int {
    $db->prepare("INSERT INTO circles (name, lead_id, level, segment, status, created_at) VALUES (?,?,?,?,?,?)")
       ->execute([$name, $leadId ?: $lead, $level, $segment, $status, gmdate('Y-m-d H:i:s')]);
    return (int) $db->lastInsertId();
};
$other  = $circle("Flow B $sfx", 'B', 'external');
$same   = $circle("Flow O $sfx", 'O', 'external');
$org    = $circle("Flow Org $sfx", 'B', 'org');
$closed = $circle("Flow Closed $sfx", 'B', 'external', 'closed');
$mine   = $circle("Flow Mine $sfx", 'B', 'external', 'open', $me);
$ids = array_column(Circles::othersFor($me, 60), 'id');
ck('coi flow: a circle for another level in my pool is shown', in_array($other, $ids, true));
ck('coi flow: …not one for my own level (that one is joinable, under Find a circle)', !in_array($same, $ids, true));
ck('coi flow: …nor another pool, a closed circle, or one I lead', !in_array($org, $ids, true) && !in_array($closed, $ids, true) && !in_array($mine, $ids, true));
ck('coi flow: …and asking to join one is still refused', !(Circles::ask($me, $other, '')['ok'] ?? true));

/* ── The page, as that member ───────────────────────────────────────────── */
$actAs = function (?int $id) use ($db): void {
    $r = new ReflectionClass('LmsAuth');
    $u = null;
    if ($id !== null) { $st = $db->prepare('SELECT * FROM lms_users WHERE id = ?'); $st->execute([$id]); $u = $st->fetch(PDO::FETCH_ASSOC) ?: null; }
    $r->setStaticPropertyValue('checked', true);
    $r->setStaticPropertyValue('cache', $u);
};
$actAs($me);
$html = render_page(AV_ROOT . '/coi/_hub.php');
$next = CoiOnboarding::forMember($me);
$nextStep = array_values(array_filter($next['steps'], static fn($s) => $s['state'] === 'now'))[0] ?? ['title' => '?', 'url' => '?', 'action' => '?'];
$view = (string) file_get_contents(AV_ROOT . '/portal/views/mentorship.php');
ck('coi page: the next step is on top of the portal view, with its own button', str_contains($view, 'class="pcard coi-next"') && str_contains($view, "'Next: '")
   && str_contains($view, 'href="<?= e($coiHere($coiNext[\'url\'])) ?>"><?= e($coiNext[\'action\']) ?></a>') && strpos($view, 'coi-next') < strpos($view, '<?= $coiHubHtml ?>'));
ck('coi page: the five steps show, the current one marked', str_contains($view, "foreach (\$coiPlan['steps'] as \$i => \$st)") && str_contains($view, 'aria-current="step"'));
ck('coi page: the hub does not draw the steps a second time', !str_contains($html, 'mn-step') && !str_contains($html, 'coi-step'));
ck('coi page: a circle for my level is marked open, with Ask to join', str_contains($html, "Flow O $sfx") && str_contains($html, 'Open to you') && str_contains($html, 'data-circle-ask="' . $same . '"'));
ck('coi page: circles for other levels are listed, with no button', str_contains($html, 'Circles running for other levels') && str_contains($html, "Flow B $sfx") && !str_contains($html, 'data-circle-ask="' . $other . '"'));
ck('coi page: the page says the member\'s level', str_contains($html, 'Your level is <b>'));
ck('coi page: links to the network and the guide', str_contains($html, 'href="/coi/network/"') && str_contains($html, 'href="/coi/start/"'));

$db->prepare("UPDATE circles SET status = 'closed' WHERE id = ?")->execute([$same]);
$html = render_page(AV_ROOT . '/coi/_hub.php');
ck('coi page: a Lead with no circle for their level is told they lead one meanwhile, not that they wait (Leads are never on the waiting list)',
   str_contains($html, "You lead Flow Mine $sfx meanwhile") && !str_contains($html, 'you are on the waiting list already') && str_contains($html, "Your circle: Flow Mine $sfx"));
$db->prepare("UPDATE circles SET status = 'closed' WHERE id = ?")->execute([$mine]);
$html = render_page(AV_ROOT . '/coi/_hub.php');
ck('coi page: with no circle for my level, it says I am on the waiting list', str_contains($html, 'you are on the waiting list already') && !str_contains($html, 'Check back soon'));
$db->prepare("UPDATE circles SET status = 'open' WHERE id = ?")->execute([$mine]);

/* ── A visitor gets the guide, not a wall ───────────────────────────────── */
$actAs(null);
$html = render_page(AV_ROOT . '/coi/index.php');
ck('coi page: a visitor gets the getting-started guide', str_contains($html, 'Getting started in your Circle of Influence') && !str_contains($html, 'mn-gate'));
ck('coi guide: a visitor\'s last button signs in and comes back to /coi/', str_contains($html, 'href="/login?next=/coi/" data-login-link>Sign in to find your circle</a>'));

/* ── The sidebar matches the circle programme ───────────────────────────── */
ck('coi page: the sidebar no longer describes fortnightly mentor pairs', !str_contains($page, 'every two weeks') && str_contains($page, 'How a circle runs') && str_contains($page, 'CircleSessions::minutes()'));

/* ── The menus link the guide ───────────────────────────────────────────── */
$c = avh_chrome_html();
ck('coi nav: "Join a Circle of Influence" is in Get involved, on desk and phone', substr_count($c['nav'], '<a href="/coi/start/">Join a Circle of Influence</a>') === 2);
ck('coi nav: …and in the footer', str_contains($c['foot'], '<a href="/coi/start/">Join a Circle of Influence</a>'));

$actAs(null);
