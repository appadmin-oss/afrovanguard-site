<?php
/**
 * tests/communitymail.test.php — Team Chat's own emails (lib/CommunityMail.php).
 *
 *   • Turning it on never mails the chat about everyone already in it.
 *   • A new member: everyone else is asked to welcome them, they get their own
 *     welcome, the bot says hello in #general, and nobody is welcomed twice.
 *   • The weekly email carries last week's messages, once per week, and never a
 *     private channel's messages to someone outside it.
 *   • Each email can be turned off, by a signed link or in settings, and a
 *     forged link does nothing.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/Community.php';
require_once AV_ROOT . '/lib/CommunityMail.php';

reset_users();
$db = Database::pdo();
Community::ensure(); Prefs::ensure();
foreach (['community_chat', 'community_chat_channel_members', 'user_prefs'] as $t) { try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {} }
Database::metaSet('community_welcomed_through', '');
Database::metaSet('community_digest_week', '');

$sent = [];
$cap = static function (array $m) use (&$sent): bool { $sent[] = $m; return true; };
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0'); unset($_ENV['AV_MAIL_DISABLED'], $_SERVER['AV_MAIL_DISABLED']);

$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$add = function (int $id, string $name, bool $org = true) use ($db, $dom): int {
    $db->prepare('INSERT INTO lms_users (id,name,email,password_hash) VALUES (?,?,?,?)')->execute([$id, $name, 'm' . $id . '@' . ($org ? $dom : 'example.com'), 'x']);
    return $id;
};
$to = static fn(array $m): string => strtolower((string) ($m['to'] ?? ''));
$addr = static fn(int $id) => 'm' . $id . '@' . strtolower($dom);
$botId = Community::botId();

$ada = $add(801, 'Ada Obi'); $tunde = $add(802, 'Tunde Bello'); $bisi = $add(803, 'Bisi Lawal');
$add(804, 'Outside Learner', false);

/* ── turning it on ──────────────────────────────────────────────────────── */
$r = CommunityMail::welcomeTick();
ck('welcome: the first run only sets the mark', !empty($r['started']) && $sent === []);
ck('welcome: a quiet run sends nothing', CommunityMail::welcomeTick()['new'] === 0 && $sent === []);

/* ── a new member ───────────────────────────────────────────────────────── */
$chidi = $add(810, 'Chidi Eze');
$add(811, 'Another Outsider', false);
$r = CommunityMail::welcomeTick();
$tos = array_map($to, $sent);
ck('welcome: one newcomer counted (not the outside account)', $r['new'] === 1);
ck('welcome: every existing chat member is emailed', in_array($addr($ada), $tos, true) && in_array($addr($tunde), $tos, true) && in_array($addr($bisi), $tos, true));
ck('welcome: the newcomer gets their own welcome', in_array($addr($chidi), $tos, true));
ck('welcome: nobody outside the org domain is emailed', !array_filter($tos, fn($t) => !str_ends_with($t, '@' . strtolower($dom))));
ck('welcome: the bot is not emailed', !in_array(strtolower(Community::BOT_EMAIL), $tos, true));
ck('welcome: one email each', count($tos) === count(array_unique($tos)) && count($tos) === 4);
$toAda = array_values(array_filter($sent, fn($m) => $to($m) === $addr($ada)))[0] ?? [];
ck('welcome: the subject names the newcomer', str_contains((string) ($toAda['subject'] ?? ''), 'Please welcome Chidi Eze'));
ck('welcome: it carries a one-click unsubscribe', str_contains(json_encode($toAda), 'List-Unsubscribe'));
$post = $db->query("SELECT author_id, channel, body FROM community_chat ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
ck('welcome: the bot says hello in #general', (int) ($post['author_id'] ?? 0) === $botId && ($post['channel'] ?? '') === 'general' && str_contains((string) $post['body'], 'Chidi Eze'));
$sent = [];
ck('welcome: nobody is welcomed twice', CommunityMail::welcomeTick()['new'] === 0 && $sent === []);

/* Several at once: one email each, naming them all. */
$add(820, 'Efe One'); $add(821, 'Femi Two');
CommunityMail::welcomeTick();
$toAda = array_values(array_filter($sent, fn($m) => $to($m) === $addr($ada)));
ck('welcome: several newcomers share one email per member', count($toAda) === 1 && str_contains((string) $toAda[0]['subject'], 'Efe One and Femi Two'));
ck('welcome: names are listed in plain words', CommunityMail::nameList(['A', 'B', 'C']) === 'A, B and C' && CommunityMail::nameList(range(1, 12), 10) === '1, 2, 3, 4, 5, 6, 7, 8, 9, 10 and 2 others');

/* Opted out. */
CommunityMail::setWants($tunde, 'welcome', false);
$sent = [];
$add(830, 'Gbenga Three');
CommunityMail::welcomeTick();
ck('welcome: a member who turned it off is not emailed', !in_array($addr($tunde), array_map($to, $sent), true) && in_array($addr($ada), array_map($to, $sent), true));

/* ── the signed link ────────────────────────────────────────────────────── */
ck('link: a forged token does nothing', !CommunityMail::stopByLink($ada, 'digest', str_repeat('0', 32)) && CommunityMail::wants($ada, 'digest'));
ck('link: another member\'s token does nothing', !CommunityMail::stopByLink($ada, 'digest', CommunityMail::token($bisi, 'digest')));
ck('link: an unknown kind does nothing', !CommunityMail::stopByLink($ada, 'all', CommunityMail::token($ada, 'all')));
ck('link: the genuine link turns it off', CommunityMail::stopByLink($bisi, 'digest', CommunityMail::token($bisi, 'digest')) && !CommunityMail::wants($bisi, 'digest'));
ck('link: …and only that kind', CommunityMail::wants($bisi, 'welcome'));
CommunityMail::setWants($bisi, 'digest', true);

/* ── the weekly email ───────────────────────────────────────────────────── */
$tz = new DateTimeZone('Africa/Lagos');
$db->exec('DELETE FROM community_chat');
$db->exec("DELETE FROM community_chat_channels WHERE ckey IN ('core','gone')");
$db->prepare("INSERT INTO community_chat_channels (ckey,label,topic,is_private,created_by,created_at) VALUES ('core','Core team','',1,?,?)")->execute([$ada, '2026-12-01 00:00:00']);
$db->prepare("INSERT INTO community_chat_channel_members (channel,user_id) VALUES ('core',?)")->execute([$ada]);
$resetChannels = static function (): void { (new ReflectionClass('Community'))->setStaticPropertyValue('channelCache', null); };
$resetChannels();
$msg = function (int $author, string $body, string $lagos, string $ch = 'general', int $parent = 0) use ($db, $tz): int {
    $utc = (new DateTimeImmutable($lagos, $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $db->prepare('INSERT INTO community_chat (author_id, body, channel, parent_id, created_at) VALUES (?,?,?,?,?)')->execute([$author, $body, $ch, $parent, $utc]);
    return (int) $db->lastInsertId();
};
$m1 = $msg($ada, 'Planning the Lagos chapter meeting', '2026-12-08 10:00');
$msg($tunde, 'Count me in', '2026-12-08 11:00', 'general', $m1);
$msg($bisi, 'Budget numbers attached', '2026-12-09 09:00', 'core');
$msg($ada, 'Too old for this week', '2026-12-06 23:00');
$msg($ada, 'Already next week', '2026-12-14 00:30');
$gone = $msg($ada, 'A deleted message', '2026-12-10 09:00'); $db->exec('UPDATE community_chat SET deleted = 1 WHERE id = ' . $gone);

CommunityMail::$now = new DateTimeImmutable('2026-12-14 07:59', $tz);
ck('digest: not before Monday 08:00 Lagos', CommunityMail::dueWeek() === null && CommunityMail::digestTick()['sent'] === 0);
CommunityMail::$now = new DateTimeImmutable('2026-12-14 08:05', $tz);
$c = CommunityMail::compile('2026-12-14');
ck('digest: last week only (Monday to Sunday, Lagos time)', ($c['general']['total'] ?? 0) === 2 && count($c['general']['messages']) === 1);
ck('digest: replies are counted on their message', ($c['general']['messages'][0]['replies'] ?? 0) === 1);
ck('digest: deleted messages are left out', !str_contains(json_encode($c), 'A deleted message'));

$sent = [];
$r = CommunityMail::digestTick();
$by = []; foreach ($sent as $m) $by[$to($m)] = $m;
ck('digest: sent once Monday 08:00 has passed', ($r['week'] ?? '') === '2026-12-14' && $r['sent'] > 0);
ck('digest: every chat member gets it', isset($by[$addr($ada)], $by[$addr($tunde)], $by[$addr($bisi)]));
$html = static fn(array $m): string => (string) ($m['html'] ?? $m['body'] ?? json_encode($m));
ck('digest: it carries the week\'s messages', str_contains($html($by[$addr($tunde)]), 'Planning the Lagos chapter meeting'));
ck('digest: a private channel reaches its member', str_contains($html($by[$addr($ada)]), 'Budget numbers attached'));
ck('digest: …and nobody outside it', !str_contains($html($by[$addr($tunde)]), 'Budget numbers attached') && !str_contains($html($by[$addr($bisi)]), 'Budget numbers attached'));
ck('digest: a channel no longer listed is left out, not treated as public', (function () use ($msg, $db, $resetChannels) {
    $msg(803, 'From a deleted channel', '2026-12-09 12:00', 'gone');
    $resetChannels();
    $c = CommunityMail::compile('2026-12-14');
    $db->exec("DELETE FROM community_chat WHERE channel = 'gone'");
    return !isset($c['gone']);
})());
$sent = [];
ck('digest: only once a week', CommunityMail::digestTick()['sent'] === 0 && $sent === []);

CommunityMail::setWants($tunde, 'digest', false);
CommunityMail::$now = new DateTimeImmutable('2026-12-21 09:00', $tz);
$msg($ada, 'Week two news', '2026-12-15 10:00');
$sent = [];
CommunityMail::digestTick();
ck('digest: a member who turned it off is not emailed', !in_array($addr($tunde), array_map($to, $sent), true) && in_array($addr($ada), array_map($to, $sent), true));

$db->exec('DELETE FROM community_chat');
CommunityMail::$now = new DateTimeImmutable('2026-12-28 09:00', $tz);
$sent = [];
ck('digest: a silent week sends nothing', !empty(CommunityMail::digestTick()['quiet']) && $sent === []);

/* ── wiring ─────────────────────────────────────────────────────────────── */
$cron = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
ck('cron: both emails run from the cron', str_contains($cron, 'CommunityMail::welcomeTick()') && str_contains($cron, 'CommunityMail::digestTick()'));
$api = (string) file_get_contents(AV_ROOT . '/community/api.php');
ck('api: the stop link and settings are served', str_contains($api, "case 'mail_stop'") && str_contains($api, "case 'mail_prefs'"));

CommunityMail::$now = null;
Mailer::fakeRoads(null);
if ($mailWas === false) putenv('AV_MAIL_DISABLED'); else { putenv('AV_MAIL_DISABLED=' . $mailWas); $_ENV['AV_MAIL_DISABLED'] = $mailWas; }
