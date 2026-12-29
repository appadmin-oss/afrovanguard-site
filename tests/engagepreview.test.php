<?php
/**
 * tests/engagepreview.test.php — a broadcast previewed before it is saved (EngageBroadcasts::preview, ADR 0152):
 *   · the email, WhatsApp, SMS and portal copies come from the code that sends them, for the list's first member;
 *   · nothing in the preview is a tracked link or a working stop link, so a click is never counted as theirs;
 *   · nothing is saved; a heading and a message are needed; the staff action is a POST with the message actions.
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
Engage::ensure(); EngageLevels::ensure(); EngageLists::ensure(); EngageBroadcasts::ensure();
$db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute(['Ngozi Preview', 'ngozi.pv' . $sfx . '@av.test']);
$uid = (int) $db->lastInsertId();
MemberRoster::ensure();
$db->prepare('INSERT INTO member_profiles (user_id, joined_on, centre) VALUES (?, ?, ?)')->execute([$uid, '2026-03-01', 'Ikeja']);
$lid = (int) EngageLists::save(0, ['name' => 'Preview ' . $sfx, 'include' => [$uid]], 'w.' . $sfx . '@av.test')['list']['id'];
$in = ['title' => 'The summit is close, {first}', 'body' => "Dear {first},\n\nThe {centre} team is going to the summit on Saturday. Come with us.", 'sms_body' => '{first}, the {centre} team goes to the summit on Saturday.',
       'url' => '/summit/', 'cta' => 'See the details', 'list_id' => $lid, 'channels' => ['email', 'whatsapp', 'sms']];
$before = (int) $db->query('SELECT COUNT(*) FROM engage_broadcasts')->fetchColumn() + (int) $db->query('SELECT COUNT(*) FROM engage_signals')->fetchColumn();

$p = EngageBroadcasts::preview($in);
ck('preview: built for the first member on the list, with their name and centre', !empty($p['ok']) && str_contains($p['who'], 'Ngozi Preview') && str_contains($p['email']['subject'], 'Ngozi') && str_contains($p['email']['html'], 'The Ikeja team'));
ck('preview: the email is the real email, with its button', str_contains($p['email']['html'], 'See the details') && str_contains($p['email']['html'], '/summit/'));
ck('preview: the email shows its stop line, linked nowhere', str_contains($p['email']['html'], 'Stop these emails') && str_contains($p['email']['html'], 'href="#stop-link"'));
ck('preview: WhatsApp carries the heading and the message, and says which template', str_contains($p['whatsapp']['text'], 'The summit is close, Ngozi') && str_contains($p['whatsapp']['text'], 'The Ikeja team') && $p['whatsapp']['template'] !== '');
ck('preview: the WhatsApp shows where the stop link goes, without a working one', str_contains($p['whatsapp']['text'], 'To stop WhatsApp messages: (the member’s own stop link)') && !str_contains($p['whatsapp']['text'], 'engage-stop.php'));
ck('preview: the SMS uses the short text and fits', str_starts_with($p['sms'], 'Ngozi, the Ikeja team goes') && mb_strlen($p['sms']) <= $p['sms_max']);
$all = json_encode($p, JSON_UNESCAPED_SLASHES);
ck('preview: no tracked link and no working stop link anywhere, so a click in it is never counted', !str_contains($all, 'go.php') && !str_contains($all, 'engage-stop.php'));
ck('preview: the portal copy is there', str_contains($p['portal']['text'], 'The Ikeja team'));
ck('preview: nothing is saved or counted', (int) $db->query('SELECT COUNT(*) FROM engage_broadcasts')->fetchColumn() + (int) $db->query('SELECT COUNT(*) FROM engage_signals')->fetchColumn() === $before);
ck('preview: a heading and a message are needed', empty(EngageBroadcasts::preview(['title' => ''] + $in)['ok']) && empty(EngageBroadcasts::preview(['body' => 'short'] + $in)['ok']));
ck('preview: an unknown placeholder is refused', str_contains((string) (EngageBroadcasts::preview(['title' => 'Hi {nickname}'] + $in)['error'] ?? ''), '{nickname}'));
$t = EngageBroadcasts::preview(['body' => "Dear {first},\n\nCome to [the venue] on Saturday with the whole team."] + $in);
ck('preview: words in square brackets can be previewed, and are flagged', !empty($t['ok']) && $t['brackets'] === true);
$s = EngageBroadcasts::preview(['list_id' => 999999] + $in);
ck('preview: with no list picked it uses a sample member', !empty($s['ok']) && $s['who'] === 'a sample member' && str_contains($s['email']['subject'], 'Ada'));

/* The portal link typed into the short text goes out once, as the tracked link (found by this preview). */
$d = EngageBroadcasts::preview(['url' => '{portal}', 'sms_body' => '{first}, your week is waiting. Pick one thing to finish by Friday: {portal}'] + $in);
$portal = EngagePersonal::portalUrl();
ck('preview: a link typed into the short text is sent once in the SMS, at the end', substr_count($d['sms'], $portal) === 1 && str_ends_with($d['sms'], 'Friday: ' . $portal));
$wb = EngageBroadcasts::preview(['url' => '{portal}', 'body' => "Dear {first},\n\nYour week is waiting at {portal} so pick one thing to finish."] + $in);
ck('preview: …and once in the WhatsApp', substr_count($wb['whatsapp']['text'], $portal) === 1);
$sent = EngageBroadcasts::message(['id' => 7, 'title' => 'T', 'body' => 'Your week is waiting: {portal}', 'sms_body' => 'Pick one thing: {portal}', 'url' => '{portal}', 'cta' => '', 'personalise' => 0, 'season' => '', 'channels' => ['sms']], $uid, EngagePersonal::context($uid), []);
$smsSent = EngageChannels::smsText($sent);
ck('send: the real SMS carries only the tracked link, so every click is counted', substr_count($smsSent, 'https://') === 1 && str_contains($smsSent, 'go.php') && !str_contains($smsSent, '{link}'));

$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('preview api: with the message actions, POST only', str_contains($api, "'engage_list_ai',\n        // …how a broadcast will look on each channel, before saving: reads only (ADR 0152).\n        'engage_bc_preview',")
    && (bool) preg_match("~case 'engage_bc_preview': \{\s*if \(\\\$method !== 'POST'\)~", $api));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('preview screen: the email is shown in a sandboxed frame with no scripts', str_contains($js, 'sandbox=""') && str_contains($js, 'f.srcdoc = d.email.html'));

$db->prepare('DELETE FROM engage_lists WHERE id = ?')->execute([$lid]);
