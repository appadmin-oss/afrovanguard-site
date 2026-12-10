<?php
/**
 * tests/giveplace.test.php — "give an amount, we place it" (lib/GivePlace.php),
 * and any amount toward an item (Appeals::creditItem).
 *
 * What matters:
 *   - the order is urgency, and it is the order the ADR describes;
 *   - a plan never puts more on a target than it still needs, and says so;
 *   - nothing is credited until the money is VERIFIED, and then once — two
 *     settles for one reference place it once;
 *   - the verified amount wins over the planned one;
 *   - part-gifts add up to whole items, and "finishes this" is honest about
 *     money already held toward the next one.
 *
 * The database is shared, so every fixture carries a random suffix and the
 * checks look only at keys this file made.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

GivePlace::ensure();
$gpS = bin2hex(random_bytes(3));

/* ── the score is the order the ADR states ───────────────────────────────── */

$gpT = static fn(string $kind, string $due, int $rem, int $tot, ?array $a = null): array
    => ['key' => $kind . ':' . random_int(1, 9999), 'kind' => $kind, 'due' => $due, 'remaining' => $rem, 'total' => $tot, 'appeal' => $a];
ck('place: today\'s need outranks this week\'s',
   GivePlace::score($gpT('need', 'today', 90000, 90000)) > GivePlace::score($gpT('need', 'this week', 90000, 90000)));
ck('place: this week\'s need outranks a one-off',
   GivePlace::score($gpT('need', 'this week', 90000, 90000)) > GivePlace::score($gpT('need', 'open', 90000, 90000)));
ck('place: any need outranks an item',
   GivePlace::score($gpT('need', 'open', 90000, 90000)) > GivePlace::score($gpT('item', 'open', 90000, 90000)));
ck('place: an urgent appeal lifts its target',
   GivePlace::score($gpT('item', 'open', 90000, 90000, ['urgent' => true])) > GivePlace::score($gpT('item', 'open', 90000, 90000, ['urgent' => false])));
ck('place: an appeal closing this week lifts its target',
   GivePlace::score($gpT('item', 'open', 90000, 90000, ['days_left' => 3])) > GivePlace::score($gpT('item', 'open', 90000, 90000, ['days_left' => 30])));
ck('place: nearly done lifts a target',
   GivePlace::score($gpT('item', 'open', 5000, 90000)) > GivePlace::score($gpT('item', 'open', 85000, 90000)));
ck('place: nearly done is a quarter left, or under the finishing figure',
   GivePlace::finishable(['remaining' => 25000, 'total' => 100000]) && !GivePlace::finishable(['remaining' => 26000, 'total' => 100000])
   && GivePlace::finishable(['remaining' => GivePlace::FINISH_NGN, 'total' => 10_000_000]));
/* Time beats nearly-done: an item one naira from finished does not jump today's lunch. */
ck('place: time beats nearly-done',
   GivePlace::score($gpT('need', 'today', 90000, 90000)) > GivePlace::score($gpT('item', 'open', 1, 90000, ['urgent' => true, 'days_left' => 1])));
$gpR = GivePlace::rank([
    ['key' => 'item:2', 'score' => 50, 'remaining' => 9000],
    ['key' => 'item:1', 'score' => 50, 'remaining' => 3000],
    ['key' => 'need:9', 'score' => 100, 'remaining' => 99000],
]);
ck('place: rank is score first, then cheapest to finish',
   array_column($gpR, 'key') === ['need:9', 'item:1', 'item:2']);

/* ── fixtures: one live appeal with a need for today and two items ────────── */

$gpA = Appeals::save(['title' => 'Place test ' . $gpS, 'status' => 'live', 'goal_ngn' => 500000, 'urgent' => 1], 'tester');
$gpNeed = Appeals::postNeed($gpA, ['cadence' => 'daily', 'title' => 'Lunch ' . $gpS, 'target_ngn' => 10000], 'tester');
$gpBook = Appeals::saveItem(['appeal_id' => $gpA, 'title' => 'Books ' . $gpS, 'kind' => 'money', 'unit_cost' => 5000,
                             'unit_label' => 'set', 'category' => 'Class', 'qty_needed' => 4], 'tester');
$gpLap  = Appeals::saveItem(['appeal_id' => $gpA, 'title' => 'Laptop ' . $gpS, 'kind' => 'money', 'unit_cost' => 200000,
                             'unit_label' => 'laptop', 'category' => 'ICT', 'qty_needed' => 2], 'tester');
$gpDraft = Appeals::save(['title' => 'Draft place ' . $gpS, 'status' => 'draft'], 'tester');
$gpHide = Appeals::saveItem(['appeal_id' => $gpDraft, 'title' => 'Hidden ' . $gpS, 'kind' => 'money', 'unit_cost' => 1000, 'qty_needed' => 3], 'tester');
$kNeed = 'need:' . (int) $gpNeed['id']; $kBook = 'item:' . (int) $gpBook['id']; $kLap = 'item:' . (int) $gpLap['id'];
$gpMine = static function () use ($kNeed, $kBook, $kLap): array {
    return array_values(array_filter(GivePlace::queue(300), static fn(array $t): bool => in_array($t['key'], [$kNeed, $kBook, $kLap], true)));
};

$gpQ = $gpMine();
ck('place: the queue holds the need and both items', count($gpQ) === 3);
ck('place: in urgency order — the need first, then the nearer-done item',
   array_column($gpQ, 'key') === [$kNeed, $kBook, $kLap]);
ck('place: a draft appeal\'s item is not somewhere a gift can land',
   GivePlace::target('item:' . (int) $gpHide['id']) === null);
ck('place: a malformed key is no target', GivePlace::target('item:1 OR 1=1') === null && GivePlace::target('appeal:1') === null);

/* ── the plan ─────────────────────────────────────────────────────────────── */

ck('place: too little is refused', empty(GivePlace::plan(50)['ok']));
ck('place: too much is a conversation, not a split', empty(GivePlace::plan(GivePlace::MAX_NGN + 1)['ok']));

$gpP = GivePlace::plan(12000, ['only' => $kNeed]);
ck('place: "only" puts nothing past what the target still needs',
   $gpP['ok'] && count($gpP['lines']) === 1 && $gpP['lines'][0]['amount'] === 10000 && $gpP['rest'] === 2000);
ck('place: and says it finishes the need', !empty($gpP['lines'][0]['finishes']) && str_contains($gpP['lines'][0]['says'], 'Finishes'));
ck('place: one appeal behind the plan names its campaign', $gpP['campaign'] === (string) Appeals::byId($gpA)['slug']);
ck('place: "only" on a finished or unknown target is refused', empty(GivePlace::plan(5000, ['only' => 'item:999999999'])['ok']));

$gpOwn = $gpMine();
$gpP2 = GivePlace::plan(17500, [], $gpOwn);
ck('place: an amount fills the most urgent first, then the next',
   array_column($gpP2['lines'], 'key') === [$kNeed, $kBook] && array_column($gpP2['lines'], 'amount') === [10000, 7500]);
ck('place: an item line says how many whole units it covers', $gpP2['lines'][1]['says'] === 'Covers 1 set');
ck('place: what the lines add up to is what was placed', $gpP2['placed'] === 17500 && $gpP2['rest'] === 0);

/* ── settle: only verified money, only once ──────────────────────────────── */

$gpRef = 'AV_TEST_PLACE_' . $gpS;
ck('place: a plan is held against its reference', GivePlace::hold($gpRef, $gpP2) && GivePlace::held($gpRef)['status'] === 'held');
ck('place: holding moves nothing yet', (int) Appeals::item((int) $gpBook['id'])['qty_funded'] === 0);

/* The verified amount wins: Paystack says ₦12,500 although ₦17,500 was planned. */
$gpS1 = GivePlace::settle($gpRef, 12500.0, 'NGN');
ck('place: settling credits what was verified, not what was planned', $gpS1['ok'] && $gpS1['placed'] === 12500);
$gpN = array_values(array_filter(Appeals::needsFor($gpA), static fn($n) => (int) $n['id'] === (int) $gpNeed['id']))[0];
ck('place: the need is met by its share', (int) $gpN['met_ngn'] === 10000 && $gpN['status'] === 'met');
$gpB = Appeals::item((int) $gpBook['id']);
ck('place: a part-gift is held toward the next unit', (int) $gpB['qty_funded'] === 0 && (int) $gpB['pledged_ngn'] === 2500);
ck('place: and comes off what finishes the item', (int) $gpB['line_ngn'] === 17500 && (int) $gpB['next_ngn'] === 2500);
ck('place: settling again places nothing', empty(GivePlace::settle($gpRef, 12500.0, 'NGN')['ok'])
   && (int) Appeals::item((int) $gpBook['id'])['pledged_ngn'] === 2500);
ck('place: the credits are readable for the thank-you',
   array_column(GivePlace::credits($gpRef), 'amount') === [10000, 2500]);
ck('place: no plan, no placement', empty(GivePlace::settle('AV_NOPLAN_' . $gpS, 5000.0, 'NGN')['ok']));

/* Placement is naira. A dollar gift is still a gift, just not split. */
$gpUsd = 'AV_TEST_USD_' . $gpS;
GivePlace::hold($gpUsd, GivePlace::plan(5000, ['only' => $kBook]));
$gpU = GivePlace::settle($gpUsd, 5000.0, 'USD');
ck('place: a non-naira gift is not split', $gpU['ok'] && $gpU['placed'] === 0
   && (string) GivePlace::held($gpUsd)['status'] === 'skipped' && (int) Appeals::item((int) $gpBook['id'])['pledged_ngn'] === 2500);

/* ── any amount adds up to whole items ───────────────────────────────────── */

ck('place: two part-gifts make a whole unit',
   !empty(Appeals::creditItem((int) $gpBook['id'], 2500)['ok']) && (int) Appeals::item((int) $gpBook['id'])['qty_funded'] === 1
   && (int) Appeals::item((int) $gpBook['id'])['pledged_ngn'] === 0);
$gpC = Appeals::creditItem((int) $gpBook['id'], 999999);
ck('place: an item takes no more than it needs', $gpC['taken'] === 15000);
$gpB = Appeals::item((int) $gpBook['id']);
ck('place: and closes when it is covered', (string) $gpB['status'] === 'funded' && (int) $gpB['qty_funded'] === 4 && (int) $gpB['pledged_ngn'] === 0);
ck('place: a covered item takes nothing', (int) (Appeals::creditItem((int) $gpBook['id'], 100)['taken'] ?? -1) === 0);
$gpGoods = Appeals::saveItem(['title' => 'Chairs ' . $gpS, 'kind' => 'goods', 'qty_needed' => 3], 'tester');
ck('place: an in-kind item takes no money', empty(Appeals::creditItem((int) $gpGoods['id'], 1000)['ok']));
ck('place: nothing is no credit', empty(Appeals::creditItem((int) $gpLap['id'], 0)['ok']));

/* "only" mode: the donor chose this one thing. If it is finished meanwhile the
   rest stays with the gift, unrestricted — it is not moved to something else. */
$gpRef2 = 'AV_TEST_ONLY_' . $gpS;
$gpLapId = (int) $gpLap['id'];
GivePlace::hold($gpRef2, GivePlace::plan(150000, ['only' => $kLap]));
Appeals::creditItem($gpLapId, 300000);                          // somebody else got there first
$gpSpare = Appeals::saveItem(['appeal_id' => $gpA, 'title' => 'Spare ' . $gpS, 'kind' => 'money', 'unit_cost' => 2000, 'qty_needed' => 50], 'tester');
$gpO = GivePlace::settle($gpRef2, 150000.0, 'NGN');
ck('place: "only" money is not moved to something the donor did not pick', $gpO['ok'] && $gpO['placed'] === 100000
   && array_column($gpO['credits'], 'key') === [$kLap]);
ck('place: and the next open thing is left alone', (int) Appeals::item((int) $gpSpare['id'])['pledged_ngn'] === 0
   && (int) Appeals::item((int) $gpSpare['id'])['qty_funded'] === 0);

/* A staff "covered" closes the money held toward that unit, or the bar counts it twice. */
$gpPen = Appeals::saveItem(['title' => 'Pens ' . $gpS, 'kind' => 'money', 'unit_cost' => 1000, 'qty_needed' => 2], 'tester');
Appeals::creditItem((int) $gpPen['id'], 1500);
Appeals::fundItem((int) $gpPen['id'], 5, 'tester');
ck('place: a hand-closed item holds nothing toward a next unit', (int) Appeals::item((int) $gpPen['id'])['pledged_ngn'] === 0);

/* ── the one road: storeIfNew settles, once ──────────────────────────────── */

$gpNeed2 = Appeals::postNeed($gpA, ['cadence' => 'weekly', 'title' => 'Diesel ' . $gpS, 'target_ngn' => 8000], 'tester');
$gpRef3 = 'AV_TEST_STORE_' . $gpS;
GivePlace::hold($gpRef3, GivePlace::plan(3000, ['only' => 'need:' . (int) $gpNeed2['id']]));
$gpEntry = ['id' => $gpRef3, 'reference' => $gpRef3, 'type' => 'card', 'name' => 'Anonymous', 'amount' => 3000, 'currency' => 'NGN', 'campaign' => 'general', 'status' => 'confirmed'];
Donations::storeIfNew($gpRef3, $gpEntry, 3000, 'general', 'NGN');
Donations::storeIfNew($gpRef3, $gpEntry, 3000, 'general', 'NGN');   // the webhook, retried
$gpN2 = array_values(array_filter(Appeals::needsFor($gpA), static fn($n) => (int) $n['id'] === (int) $gpNeed2['id']))[0];
ck('place: a verified donation settles its plan, once', (int) $gpN2['met_ngn'] === 3000 && $gpN2['status'] === 'open');

/* Behind the plan's claim, each credit row is its own once-only key: a plan
   somehow re-opened (a restore, a hand edit) still cannot land a gift twice —
   on a need that has room for it. */
Database::pdo()->prepare("UPDATE av_give_plans SET status = 'held' WHERE reference = ?")->execute([$gpRef3]);
$gpAgain = GivePlace::settle($gpRef3, 3000.0, 'NGN');
$gpN2 = array_values(array_filter(Appeals::needsFor($gpA), static fn($n) => (int) $n['id'] === (int) $gpNeed2['id']))[0];
ck('place: a re-opened plan credits nothing it already credited', $gpAgain['ok'] && $gpAgain['placed'] === 0 && (int) $gpN2['met_ngn'] === 3000);

/* ── the money path takes no lines from the browser ──────────────────────── */

$gpSrc = (string) file_get_contents(AV_ROOT . '/process-donation.php');
ck('place: init_payment plans again from the amount', str_contains($gpSrc, "GivePlace::plan((int) round(\$amount), ['only' => \$only])"));
ck('place: and never reads lines from the request', !preg_match('/\$input\[[\'"]place[\'"]\]\[[\'"]lines/', $gpSrc));
ck('place: the held plan is keyed on the server\'s own reference', str_contains($gpSrc, 'GivePlace::hold($ref, $plan)'));
/* Held once a gateway accepted, on BOTH roads: a plan only on one would leave
   the other's placed gifts silently unplaced. */
$gpInit = substr($gpSrc, (int) strpos($gpSrc, "if (\$action==='init_payment')"), 12000);
ck('place: the plan is held on the hosted road and on our own', substr_count($gpInit, '$holdPlan();') === 2);

/* ── Chioma answers from the same queue, and links to what the page charges ─ */

$gpW = ChiomaTools::run('give_where', ['amount' => 12000]);
ck('place: Chioma is offered give_where', in_array('give_where', ChiomaTools::available(false), true));
ck('place: she gets the queue, in its order, with links that open the sheet',
   !empty($gpW['targets']) && str_starts_with((string) $gpW['targets'][0]['link'], '/give/?for=')
   && $gpW['targets'][0]['what'] === (string) GivePlace::queue(1)[0]['title']);
ck('place: and how an amount would be placed, with the link for it',
   ($gpW['your_amount']['link'] ?? '') === '/give/?give=12000#place' && !empty($gpW['your_amount']['goes_to']));
ck('place: a refused amount is said, not guessed', isset(ChiomaTools::run('give_where', ['amount' => 5])['your_amount']['error']));
ck('place: the no-AI answer to "where should I give" names the most urgent',
   str_contains(Chioma::fallback('Where should I give right now?'), (string) GivePlace::queue(1)[0]['title']));
