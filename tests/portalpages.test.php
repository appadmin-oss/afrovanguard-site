<?php
/**
 * tests/portalpages.test.php — shorter portal pages (ADR 0100).
 *
 * Today: one heading for what needs doing, one progress card (no zeros, the
 * signature folded, "since" the join date), the tiles folded away.
 * Membership: four tabs, every old anchor inside a panel, the shared tabs script.
 * Projects: search, a filter, a count and "Show more", drawn as text.
 */
declare(strict_types=1);

$tv = (string) file_get_contents(AV_ROOT . '/portal/views/today.php');
ck('today: "Act now" and "Needs you" are no longer two headings for one thing: one list, "Today" (ADR 0137)', !str_contains($tv, '<h2>Act now</h2>') && !str_contains($tv, 'id="hvNeedsH"') && substr_count($tv, 'id="hvTodayH"') === 1);
ck('today: one progress card, not three blocks', substr_count($tv, 'aria-labelledby="hvJourneyH"') === 1 && !str_contains($tv, 'aria-labelledby="hvSigH"') && !str_contains($tv, '<h2>Your record</h2>')
    && strpos($tv, 'class="hv-record"') > strpos($tv, 'aria-labelledby="hvJourneyH"'));
ck('today: counts of 0 are left out of it', str_contains($tv, "static fn(\$c) => (int) \$c[0] > 0"));
ck('today: the growth signature folds away inside it', (bool) preg_match('/<details class="hv-how hv-sigbox">\s*<summary id="hvSigH">/', $tv));
ck('today: "member since" is when they joined, not the account date', str_contains($tv, "MemberRoster::joined((int) \$u['id'])") && !str_contains($tv, "since <?= e(date('Y', strtotime((string) \$u['created_at'])"));
ck('today: the menu-repeating tiles are gone (ADR 0135)', !str_contains($tv, 'hv-my'));
ck('today: the share button is still there, once', substr_count($tv, '>Share my growth</button>') === 1);

$mv = (string) file_get_contents(AV_ROOT . '/portal/views/membership.php');
preg_match_all('/aria-controls="([a-z-]+)"/', $mv, $tabs);
$panels = array_filter($tabs[1], static fn($id) => (bool) preg_match('/id="' . preg_quote($id, '/') . '" role="tabpanel" aria-labelledby="' . preg_quote($id, '/') . '-tab"/', $mv));
ck('membership: four tabs, each with its panel', $tabs[1] === ['mem-dues', 'mem-card', 'mem-commit', 'mem-ask'] && count($panels) === 4);
ck('membership: the tab bar is a real tablist the shared script drives', str_contains($mv, 'role="tablist"') && str_contains($mv, 'data-pv-tabs') && str_contains($mv, "av_asset('/portal/view-tabs.js')"));
$at = static fn(string $needle) => strpos($mv, $needle);
$in = static fn(string $needle, string $panel, ?string $next) => $at($needle) > $at('id="' . $panel . '"') && ($next === null || $at($needle) < $at('id="' . $next . '"'));
ck('membership: dues (#membership) are on the first tab', $in('id="membership"', 'mem-dues', 'mem-card'));
ck('membership: the card is on its own tab', $in("require AV_ROOT . '/portal/_card.php'", 'mem-card', 'mem-commit'));
ck('membership: commitment (#commitmentCard) on its tab, requests (#memberRequests) on theirs', $in('id="commitmentCard"', 'mem-commit', 'mem-ask') && $in('id="memberRequests"', 'mem-ask', null));
ck('membership: details say when they joined', str_contains($mv, '<dt>Member since</dt>') && str_contains($mv, 'MemberRoster::joined('));
ck('membership: the divs still balance', substr_count($mv, '<div') === substr_count($mv, '</div>'));

$js = (string) file_get_contents(AV_ROOT . '/portal/view-tabs.js');
ck('tabs: a link into a panel opens that panel; the view opens on the first', str_contains($js, "closest('[role=\"tabpanel\"]')") && str_contains($js, 'show(hit ? tabFor(hit.panel) : tabs[0], false)'));
ck('tabs: keyboard and Back work as in the Circle of Influence', str_contains($js, 'ArrowRight') && str_contains($js, 'history.pushState'));
ck('tabs: the script is stamped for caching', str_contains((string) file_get_contents(AV_ROOT . '/portal/views/membership.php'), "av_asset('/portal/view-tabs.js')"));

$pv = (string) file_get_contents(AV_ROOT . '/portal/views/projects.php');
$pj = (string) file_get_contents(AV_ROOT . '/portal/projects.js');
ck('projects: search, a filter, a count and "Show more"', str_contains($pv, 'type="search" data-prj-q') && str_contains($pv, 'data-prj-show') && str_contains($pv, 'data-prj-count') && str_contains($pv, 'data-prj-more'));
ck('projects: the filter offers mine, under way and completed', str_contains($pv, 'value="mine"') && str_contains($pv, 'value="active"') && str_contains($pv, 'value="completed"'));
ck('projects: 20 at a time, and the search box only once there are more than five', str_contains($pj, 'PAGE = 20') && str_contains($pj, 'find.hidden = state.all.length <= 5'));
ck('projects: every word must match, and nothing is drawn as HTML', str_contains($pj, 'words.every(') && !str_contains($pj, 'innerHTML'));
ck('projects: no match says so', str_contains($pj, 'No project matches'));
