<?php
/**
 * tests/calendarscreen.test.php: the month page on one screen, and usable by keyboard and screen
 * reader (ADR 0085).
 *
 * Pinned: the page renders this month with every day as a named link to its own entry in the
 * "Day by day" list; today is aria-current="date"; the grid's caption says how the keys work; a
 * status line announces the chosen day; the month links bring focus back to the month heading;
 * avcal.js moves one tab stop round the days with the arrow keys and pages months; on a desktop
 * the calendar is sized to the screen with each pane scrolling on its own; on a phone the grid
 * keeps to numbers and dots; and the whole-month list (no JavaScript) still hides nothing that
 * was listed before.
 */
declare(strict_types=1);

$render = static function (string $m = ''): string {
    $_GET = $m === '' ? [] : ['m' => $m];
    unset($_COOKIE[LmsAuth::HINT]);
    /* The runner has already printed, so the page's own headers would only warn. */
    set_error_handler(static fn(int $n, string $s): bool => str_contains($s, 'Cannot modify header information'), E_WARNING);
    ob_start();
    try { include AV_ROOT . '/events/calendar.php'; } catch (Throwable $e) { ob_end_clean(); restore_error_handler(); return 'THREW: ' . $e->getMessage(); }
    restore_error_handler();
    return (string) ob_get_clean();
};
$html = $render();
$ym = date('Y-m');
$nDays = (int) date('t');
ck('calendarscreen: the page renders this month', str_contains($html, 'class="avcal-grid"') && !str_starts_with($html, 'THREW'));

preg_match_all('~<a class="avcal-dlink" href="#d-(\d{4}-\d\d-\d\d)" data-day="\1" aria-label="([^"]+)"~', $html, $dl);
ck("calendarscreen: every day of the month is one link, $nDays of them", count($dl[1]) === $nDays && $dl[1][0] === "$ym-01" && end($dl[1]) === "$ym-$nDays");
$missing = array_filter($dl[1], static fn($d) => !str_contains($html, 'id="d-' . $d . '"'));
ck('calendarscreen: each day link lands on its own entry in the list', $dl[1] && !$missing);
$badNames = array_filter($dl[2], static fn($n) => !preg_match('/^(Today, )?(Mon|Tues|Wednes|Thurs|Fri|Satur|Sun)day \d{1,2} [A-Z][a-z]+, (no events|1 event|\d+ events)$/', $n));
ck('calendarscreen: a day is named with its weekday, date and how many events', $dl[2] && !$badNames);
$todayName = array_values(array_filter($dl[2], static fn($n) => str_starts_with($n, 'Today, ')));
ck('calendarscreen: today is named "Today", once', count($todayName) === 1 && str_contains($todayName[0], date('l j F')));
ck('calendarscreen: today\'s cell is aria-current="date", once', substr_count($html, 'aria-current="date"') === 1
   && (bool) preg_match('~<td class="avcal-dnum avcal-day--today" aria-current="date"><a class="avcal-dlink" href="#d-' . date('Y-m-d') . '"~', $html));
ck('calendarscreen: the caption says how to use the keys', (bool) preg_match('~<caption class="avev-sr">[^<]*Arrow keys move between days; Page Up and Page Down change the month\.</caption>~', $html));
ck('calendarscreen: a polite status line for the chosen day', str_contains($html, '<p class="avev-sr" id="avcal-live" role="status" aria-live="polite"></p>'));
ck('calendarscreen: the whole-month switch is a pressed/unpressed button, hidden until the script runs', str_contains($html, '<button type="button" class="avcal-all" aria-pressed="false" aria-controls="avcal-days" hidden>Show the whole month</button>'));
ck('calendarscreen: the month links bring focus to the month heading, which can take it',
   (bool) preg_match('~href="/events/calendar/\?m=\d{4}-\d\d#avcal-h" rel="prev"~', $html) && (bool) preg_match('~href="/events/calendar/\?m=\d{4}-\d\d#avcal-h" rel="next"~', $html)
   && str_contains($html, 'id="avcal-h" tabindex="-1"'));
ck('calendarscreen: the arrows have words for a screen reader', str_contains($html, '<span class="avev-sr"> (previous month)</span>') && str_contains($html, '<span class="avev-sr"> (next month)</span>'));
ck('calendarscreen: the dots are hidden from a screen reader (the name says the count)', !preg_match('~<span class="avcal-pips"(?! aria-hidden="true")~', $html));
ck('calendarscreen: the script is loaded, stamped', (bool) preg_match('~<script src="/assets/site/avcal\.js\?v=[0-9a-f]{10}" defer></script>~', $html));
ck('calendarscreen: a month with nothing on still gives every day an entry', ($far = $render(date('Y-m', strtotime('+11 months')))) !== '' && substr_count($far, 'class="avcal-dlink"') === (int) date('t', strtotime(date('Y-m-01') . ' +11 months'))
   && substr_count($far, 'class="avcal-aday') === substr_count($far, 'class="avcal-dlink"'));

/* Days with nothing new stay out of the whole-month list unless asked for; a carried-on event shows only on a chosen day. */
$css = (string) file_get_contents(AV_ROOT . '/assets/site/avcal.css');
ck('calendarscreen: an empty or quiet day, and a carried-on event, are out of the whole-month list', str_contains($css, '.avcal-aday--empty,.avcal-aday--quiet,.avcal-acont{display:none}'));
ck('calendarscreen: …but a day asked for by address, or chosen, shows', str_contains($css, '.avcal-aday:target,.avcal-aday.is-sel{display:grid}') && str_contains($css, '.avcal-aday:target .avcal-acont,.avcal-days.is-one .avcal-acont{display:block}'));
ck('calendarscreen: one-day mode shows the chosen day only', str_contains($css, '.avcal-days.is-one .avcal-aday{display:none}') && str_contains($css, '.avcal-days.is-one .avcal-aday.is-sel{display:grid;'));
$page = (string) file_get_contents(AV_ROOT . '/events/calendar.php');
ck('calendarscreen: the list keeps the old rule for what it lists', str_contains($page, "\$d['events'][\$i]['_list'] = \$full || !\$x['continues'] || \$d['day'] === 1;") && str_contains($page, "<li<?= \$x['_list'] ? '' : ' class=\"avcal-acont\"' ?>>"));

/* One screen on a desktop. */
$desk = substr($css, (int) strpos($css, '@media (min-width:1025px) and (min-height:560px){'));
$desk = substr($desk, 0, (int) strpos($desk, "\n}") + 2);
ck('calendarscreen: on a desktop the calendar is the height of the screen below the nav', str_contains($desk, 'height:calc(100dvh - var(--avcal-top,73px))') && str_contains($desk, 'grid-template-columns:minmax(0,1fr) clamp('));
ck('calendarscreen: …the grid and the side each scroll on their own, never the page', str_contains($desk, '.avcal-scroll{flex:1 1 auto;min-height:0;overflow:auto}') && str_contains($desk, '.avcal-side{display:flex;flex-direction:column;min-height:0;overflow:auto;'));
ck('calendarscreen: …and the grid fills what is left', str_contains($desk, '.avcal-grid{height:100%}'));
$phone = substr($css, (int) strpos($css, '@media (max-width:760px){'));
ck('calendarscreen: on a phone the grid is numbers and dots, one screen high', str_contains($phone, '.avcal-evrow,.avcal-bandrow,.avcal-wki{display:none}') && str_contains($phone, '.avcal-pips{display:flex;')
   && str_contains($phone, '.avcal-dlink{flex-direction:column;justify-content:center;gap:3px;min-height:44px}'));
ck('calendarscreen: motion is off when asked', str_contains($css, '@media (prefers-reduced-motion:reduce){.avcal *{transition:none!important'));
ck('calendarscreen: the chosen day is marked by more than colour', str_contains($css, '.avcal-day--sel .avcal-num{text-decoration:underline;'));

/* The script. */
$js = (string) file_get_contents(AV_ROOT . '/assets/site/avcal.js');
ck('calendarscreen: avcal.js keeps one day in the tab order (roving tabindex)', str_contains($js, "current.setAttribute('tabindex', '-1')") && str_contains($js, "a.setAttribute('tabindex', '0')")
   && str_contains($js, "a.setAttribute('tabindex', '-1');\n    a.addEventListener('click'"));
ck('calendarscreen: …arrows move a day or a week, Home and End to the week\'s ends', str_contains($js, "{ ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }") && str_contains($js, "ev.key === 'Home'") && str_contains($js, "ev.key === 'End'"));
ck('calendarscreen: …Page Up and Page Down change the month and keep the keyboard on the grid', str_contains($js, "ev.key === 'PageUp' || ev.key === 'PageDown'") && str_contains($js, "sessionStorage.setItem(KEY, '1')") && str_contains($js, 'choose(start, { focus: keyed })'));
ck('calendarscreen: …says which day is showing', str_contains($js, "say('Showing ' + a.getAttribute('aria-label'))") && str_contains($js, 'live.textContent = text'));
ck('calendarscreen: …starts on the day in the address, else today, else the first day with something on', strpos($js, "=== hash") < strpos($js, "'aria-current') === 'date'") && strpos($js, "'aria-current') === 'date'") < strpos($js, "avcal-aday--empty"));
ck('calendarscreen: …and sets the height from where the calendar starts', str_contains($js, "root.style.setProperty('--avcal-top'"));
