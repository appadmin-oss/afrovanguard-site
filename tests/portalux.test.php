<?php
/**
 * tests/portalux.test.php — the portal UX audit of 2026-12-22 (ADR 0096).
 *
 * The owner asked for an audit of the portal's UX and navigation, then "do all
 * of it, quick fixes first". This file pins each fix so it is not undone by
 * accident.
 */
declare(strict_types=1);

$shell = (string) file_get_contents(AV_ROOT . '/portal/shell.css');
$index = (string) file_get_contents(AV_ROOT . '/portal/index.php');
$ga    = (string) file_get_contents(AV_ROOT . '/assets/site/ga.js');
$tools = (string) file_get_contents(AV_ROOT . '/portal/tools.js');
$toolV = (string) file_get_contents(AV_ROOT . '/portal/views/tools.php');

/* ── A. Quick fixes ─────────────────────────────────────────────────────── */

ck('portal ux: on a phone the COI first steps wrap in two columns, never a row wider than the screen',
   (bool) preg_match('~max-width: 520px\) \{ body\.avp \.coi-steps \{ grid-template-columns:repeat\(2, minmax\(0, 1fr\)\) \} \}~', $shell)
   && !str_contains($shell, 'grid-auto-columns:minmax(140px, 1fr); overflow-x:auto'));
ck('portal ux: the To do button steps aside while the More sheet is open',
   str_contains($shell, 'body.avp.avm-locked .tdp { display:none }'));
ck('portal ux: a page leaves room under its last item for the To do button',
   (bool) preg_match('~body\.avp \.avp-content \{ padding-bottom:\d{2,}px \}~', $shell));
ck('portal ux: the cookie notice sits above the phone tab bar',
   str_contains($ga, 'bottom:calc(var(--avp-bottom-ui,0px) + 16px)'));
ck('portal ux: the theme cookie is never read when it is not set (it raised a warning on every load)',
   !preg_match("~\\\$_COOKIE\\['av_portal_theme'\\](?!\\s*\\?\\?)~", $index));
ck('portal ux: the Suite heading names the open app ("Meetings", not "Suite")',
   str_contains($tools, "heading(NAMES[key] || 'Suite')") && str_contains($tools, "heading('Suite');"));
ck('portal ux: the Suite back button says where it goes',
   str_contains($toolV, '>‹ Back to Suite</button>') && !str_contains($toolV, 'All apps'));
ck('portal ux: Suite headings keep their symbols out of what a screen reader says',
   !preg_match('~<h2>[^\w<&\s]~u', $toolV) && str_contains($toolV, '<span aria-hidden="true">◧ </span>Personal'));
ck('portal ux: the phone tab for the Quest is named like its page',
   PortalNav::TAB_LABELS['quest'] === 'Quest');

/* ── B. The menu ────────────────────────────────────────────────────────── */

$memV = (string) file_get_contents(AV_ROOT . '/portal/views/membership.php');
$setV = (string) file_get_contents(AV_ROOT . '/portal/views/settings.php');
$comV = (string) file_get_contents(AV_ROOT . '/portal/views/community.php');
$pal  = (string) file_get_contents(AV_ROOT . '/portal/palette.php');
$org  = ['org' => true];
$ids  = static fn(array $ctx): array => array_merge(...array_map(static fn($g) => array_column($g, 0), array_values(PortalNav::groups($ctx))));

ck('portal ux: Team Chat is reached from Community, not a second menu entry',
   PortalNav::SECTIONS['chat']['in'] === 'community' && !in_array('chat', $ids($org), true) && in_array('community', $ids($org), true)
   && str_contains($comV, 'href="/community/" data-goto="chat">Open Team Chat</a>'));
ck('portal ux: the phone tab bar keeps Chat for an org member',
   in_array('chat', array_column(PortalNav::tabs($org), 0), true));
ck('portal ux: Community space links stay in the portal (they bounced off Team Chat)',
   str_contains((string) file_get_contents(AV_ROOT . '/lib/community_view.php'), "'/portal/' . (\$slug !== '' ? '?space=' . rawurlencode(\$slug) : '') . '#community'"));
ck('portal ux: You holds the wallet, bills, fines and finance requests with Membership (ADR 0145)',
   array_slice(array_column(PortalNav::groups($org + ['fines' => true])['You'], 0), 0, 6) === ['profile', 'membership', 'wallet', 'bills', 'fines', 'requests']);
ck('portal ux: Settings is a page of its own, and its link is under You',
   PortalNav::SECTIONS['settings']['view'] === 'settings' && in_array('settings', PortalNav::views($org), true)
   && in_array('settings', array_column(PortalNav::groups($org)['You'], 0), true));
$moved = ['id="reminderPrefs"', 'id="engagePrefs"', 'id="breakCard"', 'id="pplCard"', 'id="privacyCard"'];
ck('portal ux: reminders, messages, a break, the People profile and your data are on Settings, once',
   count(array_filter($moved, static fn($m) => substr_count($setV, $m) === 1 && !str_contains($memV, $m))) === count($moved)
   && str_contains($setV, 'id="appearanceCard"') && str_contains($memV, 'href="#settings" data-goto="settings">Settings →</a>'));
ck('portal ux: notifications about those settings open their card, not Membership',
   str_contains((string) file_get_contents(AV_ROOT . '/lib/MemberBreak.php'), "'/portal/#breakCard'")
   && str_contains((string) file_get_contents(AV_ROOT . '/lib/PrivacyRequests.php'), "'/portal/#privacyCard'")
   && str_contains((string) file_get_contents(AV_ROOT . '/lib/Engage.php'), "'/portal/#engagePrefs'")
   && str_contains((string) file_get_contents(AV_ROOT . '/lib/ProfileGallery.php'), "'/portal/#pplCard'"));
ck('portal ux: the sidebar no longer repeats Learning and Diary under Elsewhere',
   !str_contains($index, '<span>My learning</span>') && !str_contains($index, '<span>Your Diary page</span>')
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/views/learning.php'), 'href="/academy/my"')
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/views/diary.php'), 'href="/diary/me/"'));
ck('portal ux: one search — the top bar opens the palette, which also searches the site',
   !str_contains($index, 'SiteSearch::trigger(') && str_contains($index, 'class="avp-icon-btn avn-top-search" data-cmdk="cmd"')
   && str_contains($pal, 'SiteSearch::query($q, $room)') && str_contains($pal, "'/search.php?q=' . rawurlencode(\$q)"));
$tv = (string) file_get_contents(AV_ROOT . '/portal/views/tasks.php');
$tj = (string) file_get_contents(AV_ROOT . '/portal/tasks.js');
ck('portal ux: Tasks opens as one add bar; the details open only once you type (ADR 0146)', str_contains($tv, '<div class="task-add-row">') && str_contains($tv, '<div class="task-add-more" id="taskAddMore">')
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/shell.css'), 'body.avp #taskAdd.is-open .task-add-more { display:block }'));
ck('portal ux: an empty Tasks page shows no owed card, no zero counters and no filter tabs', str_contains($tv, 'id="owe" aria-labelledby="oweH" hidden>') && str_contains($tj, 'oweCard.hidden = !n;')
   && str_contains($tj, 'if(!TC || !(TC.outstanding||TC.waiting_for_yes||TC.overdue||TC.completed)){ el.hidden=true; return; }') && str_contains($tj, "fEl.hidden = !TASKS.length && !CANC.length;"));
ck('portal ux: an empty pool, report or commitments card shrinks to its title', str_contains($tj, "poolCard.toggleAttribute('data-empty', !POOL.length);") && str_contains((string) file_get_contents(AV_ROOT . '/portal/commitments.js'), "card.toggleAttribute('data-empty', true);"));
