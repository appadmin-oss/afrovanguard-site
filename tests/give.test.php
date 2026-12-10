<?php
/**
 * tests/give.test.php — the /give/ index view helpers (give/avgv-view.php, row 9).
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

require_once AV_ROOT . '/give/avgv-view.php';

/* Order: live+urgent, live ending soon, other live, then not-live; featured first within a rank. */
$soon = gmdate('Y-m-d', strtotime('+3 days'));
$sorted = avgv_sort([
    ['slug' => 'funded', 'status' => 'funded', 'featured' => 1],
    ['slug' => 'plain', 'status' => 'live', 'featured' => 0],
    ['slug' => 'plain-featured', 'status' => 'live', 'featured' => 1],
    ['slug' => 'soon', 'status' => 'live', 'ends_on' => $soon],
    ['slug' => 'urgent', 'status' => 'live', 'urgent' => 1],
]);
ck('give: urgent live appeals lead the index', $sorted[0]['slug'] === 'urgent');
ck('give: an appeal ending within a week comes next', $sorted[1]['slug'] === 'soon');
ck('give: featured wins within the same rank', $sorted[2]['slug'] === 'plain-featured' && $sorted[3]['slug'] === 'plain');
ck('give: a funded appeal stays on the page, at the bottom', $sorted[4]['slug'] === 'funded');

ck('give: kicker says Funded for a funded appeal', avgv_kicker(['status' => 'funded', 'urgent' => 1], []) === 'Funded');
ck('give: kicker says Urgent for an urgent one', avgv_kicker(['status' => 'live', 'urgent' => 1], []) === 'Urgent');
ck('give: kicker counts the days left when ending soon',
   avgv_kicker(['status' => 'live'], ['ending_soon' => true, 'ended' => false, 'days_left' => 5]) === '5 days left'
   && avgv_kicker(['status' => 'live'], ['ending_soon' => true, 'ended' => false, 'days_left' => 1]) === '1 day left');
ck('give: otherwise the kicker is the appeal kind', avgv_kicker(['status' => 'live', 'kind' => 'equipment'], []) === 'Equipment');

ck('give: needs board labels', avgv_need_when('daily') === 'Today' && avgv_need_when('weekly') === 'This week' && avgv_need_when('once') === 'Still needed');
ck('give: bar widths are clamped to 0–100', avgv_pct(140) === 100 && avgv_pct(-5) === 0 && avgv_pct(null) === 0 && avgv_pct(64) === 64);
ck('give: lead meta joins donors and days left', avgv_lead_meta(['donors' => 112, 'days_left' => 9, 'ended' => false]) === '112 donors · 9 days left');
ck('give: lead meta never says 0 donors', avgv_lead_meta(['donors' => 0, 'days_left' => null]) === '');

$load = avgv_load();
ck('give: the loader reads the store without error', $load['error'] === false);
ck('give: and returns every section the page draws',
   isset($load['appeals'], $load['summary'], $load['needs'], $load['need_total'], $load['item_cats'], $load['item_sum']));

/* "Give an amount, we place it" — the link parameters and the item order. */
ck('give: ?give= reads whole naira', avgv_give_amount(['give' => '25,000']) === 25000 && avgv_give_amount([]) === 0);
ck('give: a typed amount wins over a chip', avgv_give_amount(['give' => '5000', 'give_other' => '12000']) === 12000);
ck('give: ?give= cannot be made huge', avgv_give_amount(['give' => str_repeat('9', 40)]) <= GivePlace::MAX_NGN + 1);
ck('give: ?for= must be a real target key', avgv_give_for(['for' => 'item:1 OR 1=1']) === null && avgv_give_for(['for' => 'appeal:2']) === null);
$ord = avgv_item_order([
    ['id' => 1, 'is_open' => false, 'kind' => 'money', 'qty_needed' => 4, 'unit_cost' => 100, 'line_ngn' => 0],
    ['id' => 2, 'is_open' => true,  'kind' => 'money', 'qty_needed' => 400, 'unit_cost' => 1000, 'line_ngn' => 390000],
    ['id' => 3, 'is_open' => true,  'kind' => 'money', 'qty_needed' => 40, 'unit_cost' => 1000, 'line_ngn' => 3000],
    ['id' => 4, 'is_open' => true,  'kind' => 'goods', 'qty_needed' => 4, 'unit_cost' => 0, 'line_ngn' => 0],
]);
ck('give: nearly-finished items first, covered last, staff order otherwise', array_column($ord, 'id') === [3, 2, 4, 1]);
ck('give: a stranger is not staff', avgv_staff() === false);
ck('give: the finish line names a figure only when it helps',
   avgv_finish_line(['finish' => true, 'remaining' => 4000]) === '₦4,000 finishes this' && avgv_finish_line(['finish' => false, 'remaining' => 4000]) === '');

/* The same give sheet on each appeal's page (give/appeal.php): which rows can be
   placed, and what a row that cannot be placed sends instead. */
$gS = bin2hex(random_bytes(3));
$gLive = Appeals::save(['title' => 'Sheet live ' . $gS, 'status' => 'live', 'goal_ngn' => 300000], 'tester');
$gLiveSlug = (string) Appeals::byId($gLive)['slug'];
$gCount = Appeals::saveItem(['appeal_id' => $gLive, 'title' => 'Desks ' . $gS, 'kind' => 'money', 'unit_cost' => 5000, 'unit_label' => 'desk', 'qty_needed' => 4], 'tester');
$gAny   = Appeals::saveItem(['appeal_id' => $gLive, 'title' => 'Pencils ' . $gS, 'kind' => 'money', 'unit_cost' => 200, 'qty_needed' => 0], 'tester');
$gDraft = Appeals::save(['title' => 'Sheet draft ' . $gS, 'status' => 'draft'], 'tester');
$gHid   = Appeals::saveItem(['appeal_id' => $gDraft, 'title' => 'Hidden desks ' . $gS, 'kind' => 'money', 'unit_cost' => 5000, 'qty_needed' => 2], 'tester');
$gPl = avgv_placeable();
$gRow = static fn(array $r): array => Appeals::item((int) $r['id']);
$gA1 = avgv_item_attrs($gRow($gCount), $gLiveSlug, $gPl);
$gA2 = avgv_item_attrs($gRow($gAny), $gLiveSlug, $gPl);
$gA3 = avgv_item_attrs($gRow($gHid), 'sheet-draft', $gPl);
ck('sheet: a counted item on a live appeal is placeable', isset($gPl['item:' . (int) $gCount['id']]));
ck('sheet: its button carries the target key, not a campaign',
   str_contains($gA1, 'data-avgv-target="item:' . (int) $gCount['id'] . '"') && !str_contains($gA1, 'data-avgv-plain'));
ck('sheet: its button opens whole units, and the amount cannot pass what it needs',
   str_contains($gA1, 'data-avgv-kind="units"') && str_contains($gA1, 'data-avgv-left="4"') && str_contains($gA1, 'data-avgv-max="20000"'));
ck('sheet: an "any number welcome" item is a plain gift to its appeal',
   !isset($gPl['item:' . (int) $gAny['id']]) && str_contains($gA2, 'data-avgv-plain="' . $gLiveSlug . '"') && !str_contains($gA2, 'data-avgv-target'));
ck('sheet: an item on an appeal that is not live is never placed', str_contains($gA3, 'data-avgv-plain="sheet-draft"') && !str_contains($gA3, 'data-avgv-target'));
ck('sheet: no campaign means the general fund', str_contains(avgv_item_attrs($gRow($gAny), '', []), 'data-avgv-plain="general"'));
ck('sheet: a title cannot break out of its attribute',
   str_contains(avgv_item_attrs(['id' => 9, 'title' => 'A "B" <c>', 'unit_label' => '', 'unit_cost' => 1, 'qty_needed' => 0, 'qty_left' => 0, 'line_ngn' => 0], '', []), 'data-avgv-item="A &quot;B&quot; &lt;c&gt;"'));
ck('sheet: a whole line within reach says what finishes it', avgv_item_nudge($gRow($gCount)) === '₦20,000 finishes this');
ck('sheet: an item with no count gets no nudge', avgv_item_nudge($gRow($gAny)) === '');

/* The appeal page uses the shared sheet, and the old one-item sheet is gone. */
$gAp = (string) file_get_contents(AV_ROOT . '/give/appeal.php');
ck('sheet: the appeal page includes the shared sheet and its script',
   str_contains($gAp, "partials/avgv-sheet.php") && str_contains($gAp, "/assets/site/avgv.js") && str_contains($gAp, 'data-avgv-root'));
ck('sheet: the appeal page no longer loads the old one-item sheet', !str_contains($gAp, 'pay-sheet.js') && !is_file(AV_ROOT . '/give/pay-sheet.js'));
ck('sheet: the appeal page passes its own slug for gifts that cannot be placed', str_contains($gAp, "avgv_item_attrs(\$it, (string) \$a['slug'], \$placeable)"));
$gJs = (string) file_get_contents(AV_ROOT . '/assets/site/avgv.js');
ck('sheet: the script runs outside /give/ and sends a plain gift with its campaign',
   str_contains($gJs, "[data-avgv-root]") && str_contains($gJs, "[data-avgv-plain]") && str_contains($gJs, "o.key ? { only: o.key } : undefined"));
