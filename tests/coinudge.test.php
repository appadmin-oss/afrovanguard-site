<?php
/**
 * tests/coinudge.test.php — weekly reminders for a circle member's next
 * onboarding step, and the Lead's view of each member's progress (ADR 0039).
 *
 * Pinned: only active members of an open circle are written to; never someone
 * waiting on their Lead, on a break, or done with all five steps; at most once
 * a week; at most NUDGE_MAX times for the same step; a new step starts its own
 * count. The Lead sees "Getting started n/5" with the next step.
 */
declare(strict_types=1);

$pdo = Database::pdo();
Circles::ensure(); CircleSessions::ensure(); Commitments::ensure(); CoiOnboarding::ensure();
if (class_exists('MemberBreak')) MemberBreak::ensure();
$sfx = bin2hex(random_bytes(4));
$now = gmdate('Y-m-d H:i:s');
$mk = static function (string $name) use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'','member','active',?)")
        ->execute([$name, strtolower(str_replace(' ', '.', $name)) . ".$sfx@nudge.test", gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$circle = static function (int $lead, string $status = 'open') use ($pdo, $sfx, $now): int {
    $pdo->prepare("INSERT INTO circles (name, lead_id, level, segment, status, created_at) VALUES (?,?,?,?,?,?)")->execute(["Nudge Circle $sfx " . random_int(1, 99999), $lead, 'O', 'org', $status, $now]);
    return (int) $pdo->lastInsertId();
};
$place = static function (int $cid, int $uid, string $status = 'active') use ($pdo, $now): void {
    $pdo->prepare('INSERT INTO circle_members (circle_id, user_id, status, created_at) VALUES (?,?,?,?)')->execute([$cid, $uid, $status, $now]);
};
$sent = static function (int $uid, ?string $step = null) use ($pdo): int {
    $q = $pdo->prepare('SELECT COUNT(*) FROM coi_onboarding_nudges WHERE user_id = ?' . ($step ? ' AND step = ?' : ''));
    $q->execute($step ? [$uid, $step] : [$uid]);
    return (int) $q->fetchColumn();
};

$lead = $mk("Nudge Lead"); $ann = $mk("Ann Stalled"); $ben = $mk("Ben Waiting"); $cy = $mk("Cy Resting"); $dee = $mk("Dee Closed");
$cid = $circle($lead);
$place($cid, $ann); $place($cid, $ben, 'pending'); $place($cid, $cy);
$closed = $circle($lead, 'closed'); $place($closed, $dee);
$pdo->prepare("INSERT INTO member_breaks (user_id, source, starts_on, until_on, ended_on, note, created_at) VALUES (?, 'self', ?, ?, '', '', ?)")
    ->execute([$cy, gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 60 * 86400), $now]);

$t0 = time();
CoiOnboarding::nudge($t0);
ck('nudge: a stalled member of an open circle gets one reminder for their next step', $sent($ann) === 1 && $sent($ann, CoiOnboarding::forMember($ann)['next']) === 1);
ck('nudge: never someone waiting on their Lead', $sent($ben) === 0);
ck('nudge: never someone on a break', $sent($cy) === 0);
ck('nudge: never a member of a closed circle', $sent($dee) === 0);
ck('nudge: never the Lead (not a member of their own circle)', $sent($lead) === 0);

CoiOnboarding::nudge($t0 + 86400);
ck('nudge: not again within the week', $sent($ann) === 1);
CoiOnboarding::nudge($t0 + 8 * 86400);
CoiOnboarding::nudge($t0 + 16 * 86400);
ck('nudge: weekly after that', $sent($ann) === 3);
CoiOnboarding::nudge($t0 + 24 * 86400);
ck('nudge: at most NUDGE_MAX times for the same step', $sent($ann) === CoiOnboarding::NUDGE_MAX);

/* A new step starts its own count. */
$first = CoiOnboarding::forMember($ann)['next'];
av_test_profile_done($ann, (string) $pdo->query("SELECT email FROM lms_users WHERE id = $ann")->fetchColumn());
$second = CoiOnboarding::forMember($ann)['next'];
CoiOnboarding::nudge($t0 + 32 * 86400);
ck('nudge: a new step is reminded on its own count', $first !== $second && $sent($ann, $second) === 1);

/* The Lead's view. */
$pr = CoiOnboarding::progressFor([$ann]);
ck('lead view: progress counts the steps done and names the next one', ($pr[$ann]['done'] ?? -1) === CoiOnboarding::forMember($ann)['done'] && is_string($pr[$ann]['next']) && $pr[$ann]['total'] === count(CoiOnboarding::STEPS));
$src = (string) file_get_contents(AV_ROOT . '/coi/_hub.php');
ck('lead view: the Lead sees "Getting started n/5 · next" per member', str_contains($src, 'CoiOnboarding::progressFor(') && str_contains($src, 'Getting started <?= (int) $ob[\'done\'] ?>/<?= (int) $ob[\'total\'] ?>'));
ck('cron: the daily cron sends the reminders', str_contains((string) file_get_contents(AV_ROOT . '/tasks/cron.php'), 'CoiOnboarding::nudge()'));
ck('schema: a migration creates the table', is_file(AV_ROOT . '/db/migrations/0025_coi_onboarding_nudges.php') && str_contains((string) file_get_contents(AV_ROOT . '/db/migrations/0025_coi_onboarding_nudges.main.sql'), 'coi_onboarding_nudges'));
