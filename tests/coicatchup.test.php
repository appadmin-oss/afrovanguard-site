<?php
/**
 * tests/coicatchup.test.php — members are placed even where the host's scheduled task does not run
 * (ADR 0142 amendment 5): opening the Circle of Influence runs the daily circle job when it is due,
 * at most once every 15 minutes, and never twice in a day.
 */
declare(strict_types=1);

$db = Database::pdo();
Circles::ensure(); CircleSessions::ensure();
$keep = [];
foreach ([CoiRegister::META, CoiRegister::PENDING, 'circles_daily_run', 'circles_catchup_at'] as $k) $keep[$k] = (string) (Database::metaGet($k) ?? '');
AvRules::save(['circles.generational' => '1', 'circles.register_auto' => '0'], 'test');
$now = time();

/* The founding list has not loaded and may not load by itself: the job still starts, and waits for staff. */
Database::metaSet(CoiRegister::META, ''); Database::metaSet(CoiRegister::PENDING, ''); Database::metaSet('circles_catchup_at', ''); Database::metaSet('circles_daily_run', gmdate('Y-m-d', $now));
$r = Circles::catchUp($now);
ck('a page view starts the job while the founding list is waiting', is_array($r) && ($r['why'] ?? '') === 'register' && !empty($r['register_waiting']));
ck('and not again within 15 minutes', Circles::catchUp($now + 60) === null);

/* The list is in: the job runs once that day. */
Database::metaSet(CoiRegister::META, gmdate('Y-m-d H:i:s') . '|test'); Database::metaSet('circles_catchup_at', ''); Database::metaSet('circles_daily_run', '');
$r = Circles::catchUp($now + 120);
ck('with the list loaded, a page view runs the daily job', is_array($r) && !empty($r['ran']));
Database::metaSet('circles_catchup_at', '');
ck('not twice the same day', Circles::catchUp($now + 200) === null);
Database::metaSet('circles_daily_run', ''); Database::metaSet('circles_catchup_at', (string) ($now + 120));
ck('a new day, but within 15 minutes of the last run: waits', Circles::catchUp($now + 300) === null);
Database::metaSet('circles_catchup_at', (string) ($now - Circles::CATCHUP_SECONDS - 5));
ck('after 15 minutes: runs', is_array(Circles::catchUp($now + 400)));

/* Two page views at once: only the first takes the run. */
Database::metaSet('circles_catchup_at', '500');
ck('two page views at once: the first takes the run, the second stands back', Circles::claimCatchUp('500', $now) === true && Circles::claimCatchUp('500', $now) === false);
ck('both pages hook it in', str_contains((string) file_get_contents(AV_ROOT . '/coi/_hub.php'), 'Circles::catchUpLater()') && str_contains((string) file_get_contents(AV_ROOT . '/portal/views/mentorship.php'), 'Circles::catchUpLater()'));

AvRules::save(['circles.register_auto' => '1'], 'test');
foreach ($keep as $k => $v) Database::metaSet($k, $v);
