<?php
/**
 * tests/launcherdock.test.php — P48: the floating launchers on a phone.
 *
 * On a link-heavy page (/people/, /academy/) a link sat under the assistant's
 * resting spot for the whole page, so the "never over a control" rule kept
 * it tucked off-screen and it could never be reached. On a phone a tucked
 * launcher now docks as a 24px tab on its edge, in the page gutter, and one
 * tap opens it. The phone menu has "Ask Chioma" as a second way in.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$r     = AV_ROOT;
$chCss = (string) file_get_contents("$r/assets/site/chioma.css");
$a1Css = (string) file_get_contents("$r/assets/site/a11y.css");
$chJs  = (string) file_get_contents("$r/assets/site/chioma.js");
$avhJs = (string) file_get_contents("$r/assets/site/avh.js");
$avhCss = (string) file_get_contents("$r/assets/site/avh.css");
$tk    = (string) file_get_contents("$r/assets/site/launcher-tuck.js");
$chrome = (string) file_get_contents("$r/partials/avh-chrome.php");

/* The phone width the dock uses is the one the tuck module calls a phone. */
ck('launcher dock: the tuck module\'s phone is up to 599px', str_contains($tk, "var PHONE = '(max-width: 599px)';"));

/* Chioma: the dock, inside the phone query, after the desktop tuck rule so it wins. */
$base = strpos($chCss, '.chioma-root:not(.is-open) .chioma-fab[data-tuck] { transform: translateX(calc(100% + 24px)); opacity: 0; pointer-events: none; }');
$dock = strpos($chCss, "@media (max-width: 599px) {\n  .chioma-root:not(.is-open) .chioma-fab[data-tuck],");
ck('launcher dock: Chioma\'s phone dock comes after its desktop tuck, so it wins on a phone', $base !== false && $dock !== false && $dock > $base);
$block = $dock === false ? '' : substr($chCss, $dock, (int) strpos($chCss, "\n}\n", $dock) - $dock);
ck('launcher dock: docked, Chioma\'s launcher stays drawn and tappable',
   str_contains($block, '[dir="rtl"] .chioma-root:not(.is-open) .chioma-fab[data-tuck] { opacity: 1; pointer-events: auto; }'));
ck('launcher dock: exactly 24px of it shows (56px button, 12px inset)',
   str_contains($block, '.chioma-root:not(.is-open) .chioma-fab[data-tuck] { transform: translateX(calc(100% - 12px)); border-radius: 28px 0 0 28px; }'));
ck('launcher dock: mirrored right-to-left',
   str_contains($block, '[dir="rtl"] .chioma-root:not(.is-open) .chioma-fab[data-tuck] { transform: translateX(calc(-100% + 12px)); border-radius: 0 28px 28px 0; }'));
ck('launcher dock: with reduced motion or Stop moving content it docks without sliding, never vanishing',
   str_contains($block, '@media (prefers-reduced-motion: reduce) { .chioma-root:not(.is-open) .chioma-fab[data-tuck] { transition: none; transform: translateX(calc(100% - 12px)); } }')
   && str_contains($block, 'html.a11y-still .chioma-root:not(.is-open) .chioma-fab[data-tuck] { transition: none; transform: translateX(calc(100% - 12px)); }'));
ck('launcher dock: the widget box still lets taps through beside the tab (only the button catches them)',
   str_contains($chCss, '.chioma-root:not(.is-open):has(> .chioma-fab[data-tuck]:not(:focus-visible)) { pointer-events: none; }'));

/* Accessibility button: mirrored on the left. */
$abase = strpos($a1Css, '.av-a11y-fab[data-tuck]{transform:translateX(calc(-100% - 24px));opacity:0;pointer-events:none}');
$adock = strpos($a1Css, "@media (max-width:599px){\n  .av-a11y-fab[data-tuck]{opacity:1;pointer-events:auto;");
ck('launcher dock: the Accessibility button docks on a phone too, after its desktop tuck', $abase !== false && $adock !== false && $adock > $abase);
ck('launcher dock: …24px showing on the left edge, mirrored right-to-left',
   str_contains($a1Css, 'transform:translateX(calc(-100% - var(--av-fab-left,16px) + 24px))')
   && str_contains($a1Css, '[dir="rtl"] .av-a11y-fab[data-tuck]{transform:translateX(calc(100% + var(--av-fab-left,16px) - 24px))'));

/* A tap on the docked tab is a tap on the button: it opens the panel. */
ck('launcher dock: a tap on the button opens the panel', str_contains($chJs, "fab.addEventListener('click', function () { setOpen(!open); });"));

/* Second way in: the phone menu. */
ck('launcher dock: the phone menu has "Ask Chioma", hidden until the widget starts',
   str_contains($chrome, '<button type="button" class="avh-drawer-ask" data-chioma-open hidden>Ask Chioma, our assistant</button>'));
ck('launcher dock: the widget reveals [data-chioma-open] buttons once it has started',
   str_contains($chJs, "document.querySelectorAll('[data-chioma-open][hidden]').forEach(function (b) { b.hidden = false; });"));
ck('launcher dock: any [data-chioma-open] opens the panel, and never closes an open one',
   str_contains($chJs, "var t = e.target.closest ? e.target.closest('[data-chioma-open]') : null;")
   && str_contains($chJs, 'if (!open) setOpen(true);'));
ck('launcher dock: the menu closes before the panel opens (else the drawer hides it)',
   str_contains($avhJs, "\$('[data-chioma-open]', drawer)?.addEventListener('click', () => close(false), true);"));
ck('launcher dock: a hidden menu entry stays hidden (its display rule does not undo [hidden])',
   str_contains($avhCss, '.avh-drawer-ask[hidden]{display:none}'));

/* Every built page carries the menu entry. */
$built = ['index.html', 'about.html', 'donate.html', 'contact.html', 'expressions/index.html', '404.html'];
$missing = array_filter($built, fn ($f) => !str_contains((string) file_get_contents("$r/$f"), 'data-chioma-open hidden>Ask Chioma'));
ck('launcher dock: every built page has the menu entry (chrome rebuilt)', $missing === []);
