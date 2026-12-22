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
