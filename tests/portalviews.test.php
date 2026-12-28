<?php
/**
 * tests/portalviews.test.php — every portal view parses.
 *
 * portal/views/inventory.php lost its closing endif in the shell rebuild. It
 * is only included when the CACENTRE bridge is configured, so every local
 * run passed while the live portal stopped half-way down the page, before
 * any of its scripts — Tasks, Volunteering, the lot — were sent.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

foreach (array_merge(glob(AV_ROOT . '/portal/views/*.php') ?: [], glob(AV_ROOT . '/portal/*.php') ?: []) as $f) {
    $out = []; $rc = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($f) . ' 2>&1', $out, $rc);
    ck('portal: ' . substr($f, strlen(AV_ROOT) + 1) . ' parses', $rc === 0);
}

/* Today's running order (Home v4), and the facts that used to be on it
   twice. Pins the promise, not the markup: positions relative to each other
   and counts of a repeated binding, so a restyle does not break them but
   pushing what needs the member below their growth does. */
$today = (string) file_get_contents(AV_ROOT . '/portal/views/today.php');

$posHero  = strpos($today, 'class="hv-hero"');
$posAsk   = strpos($today, 'id="hvAsk"');
$posNeeds = strpos($today, 'id="hvTodayH"');            /* one list since ADR 0137: what needs you, then the week */
$posWeek  = strpos($today, 'id="hvWeek"');
$posGrow  = strpos($today, 'id="hvGrowH"');
$posRec   = strpos($today, 'class="hv-record"');
$posMony  = strpos($today, 'data-goto="requests"');
ck('today: you first — the greeting and your standing open the page',
   $posHero !== false && $posHero < $posAsk && $posHero < $posNeeds);
ck('today: the composer follows you, above what needs you',
   $posAsk !== false && $posAsk > $posHero && $posAsk < $posNeeds);
ck('today: the Today list (needs you, then the week) comes first: act now, then growth, then the record',
   $posNeeds !== false && $posNeeds < $posWeek && $posWeek < $posGrow && $posWeek < $posRec);
ck('today: asking finance for money is in the menu, not repeated on Today (ADR 0135)', $posMony === false);

/* The online count was on screen three times at once. It is in the top bar
   now and nowhere on Today; tasks.js null-guards every write to the old ids. */
ck('today: the online count is not repeated on Today',
   !str_contains($today, 'kpiOnline') && !str_contains($today, 'id="onlineCount"'));
ck('today: mentorship hours are printed once, in the record',
   substr_count($today, '$mentorHoursLabel') === 1);
ck('today: the date is said once, by the week line under the greeting',
   !str_contains($today, "date('D, M j')") && substr_count($today, 'Greeting::sublineParts(') === 1);

/* An empty attention list is one line, not a list with nothing in it. */
ck('today: nothing-needs-you is a line, not an empty list',
   str_contains($today, 'Nothing needs you right now.') && str_contains($today, 'class="hv-clear"'));

/* One primary on the page (ADR 0137): the first row of the list is gold, nothing else is strong. */
ck('today: only the first row of the list gets the primary button, in gold',
   str_contains($today, "if (\$first) return '<li class=\"hv-item\"' . \$extra . '>' . \$icon . \$text . '<a href=\"' . e(\$href) . '\"' . \$go . ' class=\"hv-btn hv-btn--sm hv-btn--gold\">'")
   && substr_count($today, 'hv-btn--gold') === 1 && !str_contains($today, 'hv-btn--ink')
   && !preg_match('/hv-btn--(ink|gold)/', (string) file_get_contents(AV_ROOT . '/portal/home.js')));
/* Member psychology, not features (ADR 0137, the owner's ask of 2026-12-27). */
ck('today: ranked by importance: late or live, the growth step, a started plan, due, community, the rest',
   str_contains($today, "'rank' => \$a['tone'] === 'bad' || \$live ? 1 : (\$social ? 4 : (\$onlyDue ? 3.5 : 3))")
   && str_contains($today, "\$hvUp[] = ['rank' => 2, 'row' =>") && strpos($today, '<?php if ($hvPlanAll): ?>') < strpos($today, '</section>', strpos($today, 'class="hv-hero"'))
   && (bool) preg_match("~^usort\(\\\$hvUp, static fn\(\\\$x, \\\$y\) => \\\$x\[.rank.\] <=> \\\$y\[.rank.\]\);~m", $today)
   && strpos($today, 'usort($hvUp') < strpos($today, 'id="hvWeek"'));
ck('today: a bill that is only due never takes the gold',
   str_contains($today, "\$onlyDue = \$a['goto'] === 'membership' && \$a['tone'] !== 'bad';") && str_contains($today, "\$hvAttnRow(\$a, !\$onlyDue)")
   && str_contains($today, "\$first = \$lead && \$cta !== '' && \$hvRowN === 0;") && str_contains($today, "if (\$lead && \$cta !== '') \$hvRowN++;"));
ck('today: five rows at most, the rest behind "Show N more"', str_contains($today, '$hvUpTop = array_slice($hvUp, 0, 5); $hvUpMore = array_slice($hvUp, 5);')
   && str_contains($today, 'Show <?= count($hvUpMore) ?> more'));
ck('today: progress reads as nearness, never as an empty count', str_contains($today, ">1 step to ' . e(\$hvReward)") && str_contains($today, "\$hvProgNext = \$hvStepNext ? '1 step to '")
   && !str_contains($today, "'Step ' . (int) \$hvStepNext['n'] . ' of '") && !str_contains($today, 'of <?= HolidayGift::GIFTS ?> left'));
ck('today: what was started says Continue, and comes before what is new', str_contains($today, "'Continue my book'") && str_contains($today, '>Continue the course<')
   && !str_contains($today, 'Start a book') && !str_contains($today, 'Resume the course') && str_contains($today, "if (!(\$hvCourseNow && !\$hvStarted)) echo \$hvLiBook;"));
ck('today: plain, positive words; nothing that threatens', !preg_match('/Not paid|You will lose|lose your|or else|last chance/i', $today) && str_contains($today, 'Renew to stay a verified member'));
ck('today: what is waiting for them (the gift, then the letter) comes first after the alignment, not last',
   strpos($today, 'id="hvGift"') < strpos($today, 'id="avpGoogleCard"') && strpos($today, 'id="hvGift"') < strpos($today, "_year-letter.php'")
   && strpos($today, "_year-letter.php'") < strpos($today, 'class="hv-today"')
   && strpos($today, 'class="hv-today-ft"') < strpos($today, 'aria-labelledby="hvEvH"'));
ck('today: zero states say nothing rather than "0"', str_contains($today, "if (\$jHavePts > 0) \$hvProgSub .=") && str_contains($today, '<?php if ($hvGiftDone > 0): ?>')
   && !str_contains($today, 'Nothing counted yet'));
ck('today: an event at midnight shows its date, not "12:00am"', str_contains($today, "(?:12:00\\s*am|00:00)"));
