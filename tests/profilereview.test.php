<?php
/**
 * tests/profilereview.test.php — a member edits their own profile and the AI reads the change
 * first (lib/ProfileReview.php, ADR 0146).
 *
 * Pinned: numbers and list choices save at once; a new name, place or about is read by the AI
 * and saved, declined with a reason, or held for the office; while the AI cannot answer the
 * change waits and the cron asks again; the AI never sees phones or the emergency contact;
 * nobody decides their own change; the member sees the old details until a change passes.
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/people.php';

$pdo = Database::pdo();
av_team_ensure($pdo);
ProfileReview::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$mail = "prof.$sfx@example.org";
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute(["Ada Prof $sfx", $mail, gmdate('Y-m-d H:i:s')]);
$uid = (int) $pdo->lastInsertId();
$good = av_test_essentials() + ['profession' => 'Health and care', 'location' => 'Ibadan, Oyo', 'about' => 'I run a community pharmacy and teach first aid at weekends.'];
ck('profile review: the member starts with a complete profile', MemberSetup::save($uid, $mail, $good)['ok']);
$st0 = MemberSetup::state($uid);

$seen = [];
$verdict = ['ok' => true, 'verdict' => 'apply', 'reason' => 'fine', 'via' => 'test'];
ProfileReview::$reviewer = static function (array $was, array $now) use (&$seen, &$verdict) { $seen[] = [$was, $now]; return $verdict; };

$r = ProfileReview::submit($uid, $mail, []);
ck('profile review: nothing changed saves nothing', $r['ok'] && $r['status'] === 'unchanged' && $seen === []);

$r = ProfileReview::submit($uid, $mail, ['profession' => 'Teaching and education', 'ec_relation' => 'Sibling']);
ck('profile review: a list choice saves at once, without the AI', $r['status'] === 'applied' && MemberSetup::state($uid)['profession'] === 'Teaching and education' && $seen === []);

$r = ProfileReview::submit($uid, $mail, ['about' => 'Call me on 0803 123 4567 for anything at all.']);
ck('profile review: a phone number in About you is refused before the AI', !$r['ok'] && $seen === [] && MemberSetup::state($uid)['about'] === $st0['about']);
$r = ProfileReview::submit($uid, $mail, ['profession' => 'Pharmacist']);
ck('profile review: the joining rules still apply (a profession off the list)', !$r['ok'] && $r['code'] === 'invalid');

$r = ProfileReview::submit($uid, $mail, ['location' => 'Lagos, Lagos']);
ck('profile review: a new place is read by the AI and saved when fine', $r['status'] === 'applied' && count($seen) === 1 && MemberSetup::state($uid)['location'] === 'Lagos, Lagos');
ck('profile review: the AI is never shown a phone, the birthday or the emergency contact',
    array_keys($seen[0][1]) === ProfileReview::READ && !str_contains(json_encode($seen), $good['phone']) && !str_contains(json_encode($seen), $good['ec_name']));

$verdict = ['ok' => true, 'verdict' => 'decline', 'reason' => 'the about text advertises a business', 'via' => 'test'];
$r = ProfileReview::submit($uid, $mail, ['about' => 'Buy cheap phones from my shop today, best prices in Lagos!']);
ck('profile review: a declined change is not saved, and the member is told why', !$r['ok'] && $r['status'] === 'declined' && str_contains($r['error'], 'advertises') && MemberSetup::state($uid)['about'] === $st0['about']);

$verdict = ['ok' => true, 'verdict' => 'office', 'reason' => 'the new name looks like a different person', 'via' => 'test'];
$r = ProfileReview::submit($uid, $mail, ['first_name' => 'Chukwuemeka', 'last_name' => 'Obi']);
$p = ProfileReview::pending($uid);
ck('profile review: a name that looks like someone else waits for the office, the old name stays', $r['ok'] && $r['status'] === 'held' && $p && $p['waits_for'] === 'office'
    && MemberSetup::state($uid)['first_name'] === $st0['first_name']);
$n = count($seen);
ProfileReview::retryHeld();
ck('profile review: the cron does not re-ask the AI about a change waiting for the office', count($seen) === $n && ProfileReview::pending($uid) !== null);

$d = ProfileReview::decide($p['id'], true, $mail);
ck('profile review: nobody decides their own change', !$d['ok'] && $d['code'] === 'own' && ProfileReview::pending($uid) !== null);
$d = ProfileReview::decide($p['id'], false, "office.$sfx@example.org");
ck('profile review: a decline needs a reason the member is shown', !$d['ok'] && ProfileReview::pending($uid) !== null);
$d = ProfileReview::decide($p['id'], true, "office.$sfx@example.org");
ck('profile review: the office saves it, once', $d['ok'] && MemberSetup::state($uid)['first_name'] === 'Chukwuemeka' && ProfileReview::pending($uid) === null
    && !ProfileReview::decide($p['id'], true, "office.$sfx@example.org")['ok']);
$row = array_values(array_filter(ProfileReview::queue('applied'), static fn($c) => $c['id'] === $p['id']))[0] ?? [];
ck('profile review: the office list shows the words read, never a phone', ($row['new']['first_name'] ?? '') === 'Chukwuemeka' && !isset($row['new']['phone']) && !str_contains(json_encode($row), $good['phone']));

$verdict = ['ok' => false];
$r = ProfileReview::submit($uid, $mail, ['location' => 'Abuja, FCT']);
ck('profile review: while the AI cannot answer, the change waits and the old place stays', $r['status'] === 'held' && ProfileReview::pending($uid)['waits_for'] === 'ai' && MemberSetup::state($uid)['location'] === 'Lagos, Lagos');
$r2 = ProfileReview::submit($uid, $mail, ['location' => 'Kano, Kano']);
$cnt = $pdo->prepare("SELECT COUNT(*) FROM profile_reviews WHERE user_id = ? AND status = 'held'");
$cnt->execute([$uid]);
ck('profile review: a newer edit replaces one still waiting', (int) $cnt->fetchColumn() === 1);
$verdict = ['ok' => true, 'verdict' => 'apply', 'reason' => '', 'via' => 'test'];
ck('profile review: the cron asks again and saves it', ProfileReview::retryHeld() >= 1 && MemberSetup::state($uid)['location'] === 'Kano, Kano');

$a = $pdo->prepare("SELECT GROUP_CONCAT(action), GROUP_CONCAT(detail) FROM lms_audit WHERE target = ? AND action LIKE 'profile_review%'");
$a->execute(['user:' . $uid]);
[$acts, $sums] = $a->fetch(PDO::FETCH_NUM);
ck('profile review: every decision is audited by field name, never by value', str_contains((string) $acts, 'profile_review_applied') && str_contains((string) $acts, 'profile_review_declined')
    && !str_contains((string) $sums, 'Kano') && !str_contains((string) $sums, 'Buy cheap'));

$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('profile review: the office actions are management-only', (bool) preg_match("/'profile_reviews', 'profile_review_decide'/", $api));
$ep = (string) file_get_contents(AV_ROOT . '/portal/profile-update.php');
ck('profile review: the endpoint checks CSRF, limits saves and takes the account from the session',
    str_contains($ep, 'av_csrf_require();') && str_contains($ep, "av_rate_ok('profile_review_'") && str_contains($ep, "ProfileReview::submit((int) \$u['id'], (string) (\$u['email'] ?? '')"));
ProfileReview::$reviewer = null;
