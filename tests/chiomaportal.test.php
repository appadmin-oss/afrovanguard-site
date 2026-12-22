<?php
/**
 * tests/chiomaportal.test.php — Chioma knows the member portal (ADR 0102).
 *
 * The owner: "Chioma has no idea what is going on and cannot find a page." She
 * searched only the public site index, so "where do I pay my dues" found nothing;
 * she could not read a /portal/#… link; her "my record" knew only courses and
 * NextGen Vanguard; and the portal did not load her at all.
 */
declare(strict_types=1);

$db = Database::pdo();
$sfx = random_int(100000, 999999);

/* ── Finding portal pages ──────────────────────────────────────────────── */
$first = static fn(string $q): string => (string) (PortalNav::find($q, 1)[0]['url'] ?? '');
ck('find: dues → Membership', $first('Where do I pay my dues?') === '/portal/#membership');
ck('find: tasks → Tasks', $first('where are my tasks') === '/portal/#tasks');
ck('find: a circle → the Find a circle tab', $first('how do I find a circle') === '/portal/#find-a-circle');
ck('find: my card → the card tab', $first('my membership card') === '/portal/#mem-card');
ck('find: a wrong name → Ask for a change', $first('change my name') === '/portal/#memberRequests');
ck('find: a birthday gift → Wallet', $first('where is my birthday gift') === '/portal/#wallet');
ck('find: a meeting → Meetings', $first('schedule a meeting') === '/portal/#meetings');
ck('find: nothing for a question the portal does not answer', PortalNav::find('when was afrovanguard founded', 3, 3) === []);
$bad = [];
foreach (array_keys(PortalNav::ABOUT) as $id) {
    $about = PortalNav::about('/portal/#' . $id);
    if (!$about || $about['url'] !== '/portal/' . ($id === 'overview' ? '' : '#' . $id)) $bad[] = $id;
}
ck('about: every place in the map opens by its link', $bad === []);
$sections = array_keys(array_filter(PortalNav::SECTIONS, static fn($s) => ($s['view'] ?? '') !== '' || isset($s['href'])));
ck('map: every portal page with a view is described (a new page is not invisible to Chioma)', array_diff($sections, array_keys(PortalNav::ABOUT), ['chat']) === []);

/* ── Her tools ─────────────────────────────────────────────────────────── */
ChiomaTools::reset(); ChiomaTools::setVisitor(null);
$r = ChiomaTools::run('site_search', ['query' => 'pay my dues']);
ck('site_search: a portal page comes first, typed Portal', ($r['results'][0]['url'] ?? '') === '/portal/#membership' && ($r['results'][0]['type'] ?? '') === 'Portal');
ck('site_search: signed out, she is told to send them to sign in first', str_contains((string) ($r['note'] ?? ''), '/login/'));
$pr = ChiomaTools::run('page_read', ['path' => 'https://afrovanguard.org.ng/portal/#mentorship']);
ck('page_read: a portal link (fragment and all) reads as its page, not "No page"', ($pr['path'] ?? '') === '/portal/#mentorship' && str_contains((string) ($pr['text'] ?? ''), 'Circle of Influence'));

$db->prepare('INSERT INTO lms_users (name, email, password_hash, role, status, email_verified, created_at) VALUES (?,?,?,?,?,1,?)')
   ->execute(["Chi Test $sfx", "chi.$sfx@example.com", 'x', 'member', 'active', gmdate('Y-m-d H:i:s')]);
$uid = (int) $db->lastInsertId();
ChiomaTools::setVisitor(['id' => $uid, 'name' => "Chi Test $sfx", 'email' => "chi.$sfx@example.com"]);
$me = ChiomaTools::run('my_overview', []);
ck('my_overview: has their membership, with where to pay', isset($me['membership']['state']) && $me['membership']['where'] === '/portal/#membership');
ck('my_overview: has their circle, with where it is', ($me['circle']['state'] ?? '') === 'not in a circle yet' && $me['circle']['where'] === '/portal/#mentorship');
ck('my_overview: has their to-do list', array_key_exists('to_do', $me) && ($me['to_do_where'] ?? '') === '/portal/#tasks');
ChiomaTools::setVisitor(null);

/* ── Her words, and the portal ─────────────────────────────────────────── */
ck('prompt: she is told the portal exists, how to find its pages, and to search before saying one does not exist',
   str_contains(Chioma::systemPrompt([], true), 'Know the member portal') && str_contains(Chioma::systemPrompt([], true), 'Never say a portal page does not exist without searching'));
ck('fallback (no AI): inside the portal, a question gets the page', str_contains(Chioma::fallback('Where do I pay my dues?', '/portal/'), '/portal/#membership'));
ck('fallback: a word only in a page\'s description is not a match ("office" is the office, not Ask for a change)', str_contains(Chioma::fallback('where is your office', '/portal/'), 'Egbeda'));
ck('fallback: …and a question about the organisation still gets the organisation', str_contains(Chioma::fallback('when was afrovanguard founded', '/portal/'), '2017'));
$idx = (string) file_get_contents(AV_ROOT . '/portal/index.php');
ck('portal: Chioma is loaded in the portal', str_contains($idx, "av_asset('/assets/site/chioma.js')"));
$js = (string) file_get_contents(AV_ROOT . '/assets/site/chioma.js');
ck('portal: she is told the page the member is on (the view in the hash), not just /portal/', str_contains($js, "location.pathname + (routeKey() === 'portal' ? location.hash : '')"));
ck('portal: her button stands above the To do button, clear of the tab bar', str_contains((string) file_get_contents(AV_ROOT . '/portal/shell.css'), 'body.avp .chioma-root {'));
