<?php
/** tests/formguard.test.php — form protection (lib/FormGuard.php). Run via tests/run.php. */
declare(strict_types=1);
$db = Database::pdo();
FormGuard::ensure();
$db->exec('DELETE FROM form_blocks'); $db->exec('DELETE FROM form_events');
foreach (['AV_TURNSTILE_SECRET', 'AV_FORMGUARD_TURNSTILE', 'AV_FORMGUARD_IP_DAY'] as $k) putenv($k);
FormGuard::$ipOverride = '102.89.34.7';
$ok = ['email' => 'ada@example.org', 'name' => 'Ada Okafor', 'text' => 'Hello, I would like to volunteer at the Alimosho centre on Saturdays.'];

ck('fg: a plain message passes', FormGuard::check('contact', $ok)['verdict'] === 'pass');
ck('fg: a filled honeypot is dropped silently', ($r = FormGuard::check('contact', $ok + ['hp' => 'x']))['verdict'] === 'blocked' && $r['silent']);
ck('fg: CIDR v4 matching', FormGuard::ipMatches('102.89.34.7', '102.89.0.0/16') && !FormGuard::ipMatches('102.90.1.1', '102.89.0.0/16'));
ck('fg: CIDR v6 matching', FormGuard::ipMatches('2001:db8::5', '2001:db8::/32') && !FormGuard::ipMatches('2001:db9::5', '2001:db8::/32'));
ck('fg: a range too wide is refused', !FormGuard::block('ip', '0.0.0.0/4', '', 'tester')['ok']);
ck('fg: you cannot block your own connection', !FormGuard::block('ip', '102.89.34.7', '', 'tester')['ok']);
FormGuard::$ipOverride = '41.58.1.2';
ck('fg: an IP range is blocked', FormGuard::block('ip', '102.89.0.0/16', 'spammer', 'tester')['ok']);
FormGuard::$ipOverride = '102.89.34.7';
ck('fg: …and a sender inside it is dropped silently', FormGuard::check('contact', $ok)['verdict'] === 'blocked');
FormGuard::$ipOverride = '197.210.5.5';
FormGuard::block('email', 'pest@example.com', '', 'tester'); FormGuard::block('domain', 'spamco.net', '', 'tester'); FormGuard::block('phone', '0803 999 8888', '', 'tester');
FormGuard::block('name', 'John Spammer', '', 'tester'); FormGuard::block('phrase', 'cheap followers', '', 'tester');
ck('fg: a blocked email', FormGuard::check('contact', ['email' => 'PEST@example.com'] + $ok)['verdict'] === 'blocked');
ck('fg: a blocked domain (and its subdomains)', FormGuard::check('contact', ['email' => 'a@mail.spamco.net'] + $ok)['verdict'] === 'blocked');
ck('fg: a blocked phone, typed another way', FormGuard::check('contact', ['phone' => '+234 803 999 8888'] + $ok)['verdict'] === 'blocked');
ck('fg: a blocked name', FormGuard::check('contact', ['name' => 'john  spammer'] + $ok)['verdict'] === 'blocked');
ck('fg: a blocked phrase', FormGuard::check('contact', ['text' => 'Buy cheap followers now for your page today'] + $ok)['verdict'] === 'blocked');
$fgRemote = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['HTTP_CF_IPCOUNTRY'] = 'XX'; FormGuard::block('country', 'XX', '', 'tester');
$_SERVER['REMOTE_ADDR'] = '172.70.1.1';   // a Cloudflare edge
ck('fg: a blocked country (Cloudflare header)', FormGuard::check('contact', ['email' => 'c@example.org'] + $ok)['verdict'] === 'blocked');
$_SERVER['REMOTE_ADDR'] = '8.8.4.4';      // straight to the origin: the header is anyone's to type
FormGuard::$ipOverride = '197.210.5.6';   // a fresh sender, under the per-IP limit
ck('fg: the country header is ignored when the request did not come through Cloudflare', FormGuard::country() === ''
    && FormGuard::check('contact', ['email' => 'c2@example.org', 'text' => 'Good evening, is the Egbeda centre open on public holidays?'] + $ok)['verdict'] === 'pass');
putenv('AV_TRUSTED_PROXIES=8.8.4.0/24');
ck('fg: …and believed from a proxy listed in AV_TRUSTED_PROXIES', FormGuard::country() === 'XX');
putenv('AV_TRUSTED_PROXIES');
if ($fgRemote === null) unset($_SERVER['REMOTE_ADDR']); else $_SERVER['REMOTE_ADDR'] = $fgRemote;
unset($_SERVER['HTTP_CF_IPCOUNTRY']);
$db->exec('DELETE FROM form_blocks'); $db->exec('DELETE FROM form_events');

FormGuard::$ipOverride = '105.112.0.1';
$spam = ['email' => 'x@mailinator.com', 'name' => 'SEO', 'text' => 'We offer SEO service and backlinks to rank your website on the first page of google http://bit.ly/a http://x.example http://y.example'];
ck('fg: obvious spam is dropped', FormGuard::check('contact', $spam)['verdict'] === 'blocked');
$mild = ['email' => 'b@example.org', 'name' => 'B', 'text' => 'Do you need a guest post on our blog? See http://a.example and http://b.example'];
ck('fg: doubtful text is held for a person, with its fields', ($h = FormGuard::check('contact', $mild + ['payload' => ['message' => $mild['text']]]))['verdict'] === 'held' && $h['silent']);
ck('fg: safeguarding is never dropped, only held', FormGuard::check('safeguarding', $spam, ['never_drop' => true])['verdict'] === 'held');
ck('fg: a form sent in under 2.5 s scores', in_array('filled in under 2.5 s (+4)', FormGuard::check('contact', ['email' => 'q@example.org', 'text' => 'Hello there, quick note about volunteering next week.', 'ms' => 800])['reasons'], true));
FormGuard::$ipOverride = '105.112.0.9';
for ($i = 0; $i < 6; $i++) FormGuard::check('contact', ['email' => "p$i@example.org", 'text' => "A normal message number $i about the summit seats."]);
ck('fg: one IP is slowed after 6 in an hour on a form', FormGuard::check('contact', ['email' => 'p9@example.org', 'text' => 'Another message about the summit.'])['verdict'] === 'limited');
FormGuard::$ipOverride = '105.112.0.20';
for ($i = 0; $i < 5; $i++) FormGuard::check('wish', ['text' => 'hi', 'hp' => 'bot']);
ck('fg: 5 refusals in a day block that IP automatically for 7 days', (int) $db->query("SELECT COUNT(*) FROM form_blocks WHERE kind = 'ip' AND value = '105.112.0.20' AND expires_at <> ''")->fetchColumn() === 1);
putenv('AV_TURNSTILE_SECRET=s'); putenv('AV_FORMGUARD_TURNSTILE=required');
FormGuard::$ipOverride = '105.112.0.30';
FormGuard::$turnstile = static fn(string $t, string $ip): bool => $t === 'good';
ck('fg: Turnstile required: a bad token is refused', FormGuard::check('contact', $ok + ['turnstile' => 'bad'])['verdict'] === 'blocked');
ck('fg: …a good one passes', FormGuard::check('contact', ['email' => 'z@example.org'] + $ok + ['turnstile' => 'good'])['verdict'] === 'pass');
putenv('AV_FORMGUARD_TURNSTILE');
ck('fg: Turnstile score mode: a bad token adds 4, not a refusal', ($t = FormGuard::check('contact', ['email' => 'y@example.org', 'text' => 'A note about the Saturday class, thank you.', 'turnstile' => 'bad']))['verdict'] === 'pass'
    && $t['score'] === 4 && in_array('turnstile failed (+4)', $t['reasons'], true));
ck('fg: …and with other doubts it is held', FormGuard::check('contact', ['email' => 'y2@example.org', 'text' => 'Quick note about the Saturday class, thanks.', 'turnstile' => 'bad', 'ms' => 900])['verdict'] === 'held');
FormGuard::$turnstile = static fn(): bool => throw new RuntimeException('Turnstile must not be asked when no secret is set');
putenv('AV_TURNSTILE_SECRET');
ck('fg: without a secret Turnstile is not asked at all', FormGuard::check('contact', ['email' => 'y3@example.org', 'text' => 'Hello, may I visit the centre on Monday?'])['verdict'] === 'pass');
FormGuard::$turnstile = null;
$db->exec('DELETE FROM form_blocks'); $db->exec('DELETE FROM form_events');

/* The other two limits. */
putenv('AV_FORMGUARD_IP_DAY=3');
FormGuard::$ipOverride = '105.112.1.1';
foreach (['contact', 'wish', 'subscribe'] as $i => $form) FormGuard::check($form, ['email' => "d$i@example.org", 'text' => "Day message $i about the programme."]);
ck('fg: one IP across all forms is slowed at AV_FORMGUARD_IP_DAY', in_array('rate: ip per day', FormGuard::check('comment', ['email' => 'd9@example.org', 'text' => 'One more about the programme.'])['reasons'], true));
putenv('AV_FORMGUARD_IP_DAY');
for ($i = 0; $i < 4; $i++) { FormGuard::$ipOverride = "105.112.2.$i"; FormGuard::check('contact', ['email' => 'same@example.org', 'text' => "Message $i from the same person, different words."]); }
FormGuard::$ipOverride = '105.112.2.99';
ck('fg: one email is slowed after 4 a day on a form, whatever the IP', ($l = FormGuard::check('contact', ['email' => 'Same@Example.org', 'text' => 'And a fifth one.']))['verdict'] === 'limited'
    && !$l['silent'] && $l['message'] !== '');
ck('fg: …but the same email may still use another form', FormGuard::check('wish', ['email' => 'same@example.org', 'text' => 'Happy birthday, sister!'])['verdict'] === 'pass');
$db->exec('DELETE FROM form_events');

/* The content score, one signal at a time. */
FormGuard::$ipOverride = '105.112.3.1';
$same = 'We would love to partner with your organisation on the youth summit this year.';
FormGuard::check('contact', ['email' => 'r1@example.org', 'text' => $same]);
FormGuard::$ipOverride = '105.112.3.2';
ck('fg: the same text sent again scores 4', in_array('same text sent 1 time(s) before', FormGuard::check('contact', ['email' => 'r2@example.org', 'text' => "  We would LOVE to partner with your organisation\non the youth summit this year. "])['reasons'], true));
FormGuard::$ipOverride = '105.112.3.3'; FormGuard::check('contact', ['email' => 'r3@example.org', 'text' => $same]);
FormGuard::$ipOverride = '105.112.3.4';
ck('fg: …and a fourth copy is dropped', FormGuard::check('contact', ['email' => 'r4@example.org', 'text' => $same])['verdict'] === 'blocked');
FormGuard::$ipOverride = '105.112.3.5';
ck('fg: a disposable email scores 4', in_array('disposable email (+4)', FormGuard::check('contact', ['email' => 'k@yopmail.com', 'text' => 'Please tell me about the mentorship programme.'])['reasons'], true));
ck('fg: a message mostly in capitals scores 2', in_array('mostly capitals (+2)', FormGuard::check('contact', ['email' => 'k2@example.org', 'text' => 'PLEASE CALL ME BACK ABOUT THE PROGRAMME AS SOON AS YOU CAN TODAY THANK YOU'])['reasons'], true));
ck('fg: a short message in capitals does not', !in_array('mostly capitals (+2)', FormGuard::check('contact', ['email' => 'k3@example.org', 'text' => 'THANK YOU SO MUCH'])['reasons'], true));
ck('fg: one link is fine', FormGuard::check('contact', ['email' => 'k4@example.org', 'text' => 'Our school page is https://school.example if it helps.'])['score'] === 0);
ck('fg: no_score skips the content score', FormGuard::check('contact', ['email' => 'k5@example.org', 'text' => 'casino bitcoin forex http://bit.ly/x http://a.example http://b.example'], ['no_score' => true])['verdict'] === 'pass');
ck('fg: a fast form with a positive time only (0 or missing is not scored)', FormGuard::check('contact', ['email' => 'k6@example.org', 'text' => 'Hello from Ikotun, about Saturday.', 'ms' => 0])['score'] === 0);
ck('fg: never_drop does not rescue a filled honeypot', FormGuard::check('safeguarding', ['text' => 'x', 'hp' => 'bot'], ['never_drop' => true])['verdict'] === 'blocked');
$db->exec('DELETE FROM form_events');

/* Held submissions: release and discard. */
FormGuard::$ipOverride = '105.112.4.1';
$held = FormGuard::check('contact', $mild + ['payload' => ['message' => $mild['text'], 'email' => $mild['email']]]);
ck('fg: a held submission keeps its fields; a passing one keeps none', $held['verdict'] === 'held'
    && (string) $db->query('SELECT payload FROM form_events WHERE id = ' . $held['id'])->fetchColumn() !== ''
    && $db->query('SELECT payload FROM form_events WHERE id = ' . FormGuard::check('contact', ['email' => 'n@example.org', 'text' => 'A clean note about Saturday.'])['id'])->fetchColumn() === null);
ck('fg: the held queue lists it', in_array($held['id'], array_map('intval', array_column(FormGuard::events('held'), 'id')), true));
$rel = FormGuard::release($held['id'], 'tester');
ck('fg: release marks it released by the person', $rel['ok'] && (string) $db->query('SELECT released_by FROM form_events WHERE id = ' . $held['id'])->fetchColumn() === 'tester');
ck('fg: …and it leaves the held queue', !in_array($held['id'], array_map('intval', array_column(FormGuard::events('held'), 'id')), true));
ck('fg: a submission cannot be released twice', !FormGuard::release($held['id'], 'tester')['ok']);
ck('fg: only a held submission can be released', !FormGuard::release(FormGuard::check('contact', ['email' => 'n2@example.org', 'text' => 'Another clean note.'])['id'], 'tester')['ok']);
FormGuard::$ipOverride = '105.112.4.2';
$h2 = FormGuard::check('contact', ['email' => 'pushy@spam-agency.example', 'name' => 'P', 'text' => 'Want a guest post placed on your site? Rates at http://c.example and http://d.example', 'payload' => ['message' => 'x']]);
ck('fg: (fixture) the second doubtful message is held', $h2['verdict'] === 'held');
FormGuard::$ipOverride = '41.58.9.9';   // the person discarding is elsewhere
$dis = FormGuard::discard($h2['id'], 'tester', 'domain');
ck('fg: discard throws the fields away', $dis['ok'] && $db->query('SELECT payload FROM form_events WHERE id = ' . $h2['id'])->fetchColumn() === null
    && (string) $db->query('SELECT verdict FROM form_events WHERE id = ' . $h2['id'])->fetchColumn() === 'discarded');
ck('fg: …and can block the sender\'s domain', ($dis['blocked']['ok'] ?? false)
    && (int) $db->query("SELECT COUNT(*) FROM form_blocks WHERE kind = 'domain' AND value = 'spam-agency.example'")->fetchColumn() === 1);
ck('fg: discard refuses a block kind it does not offer', FormGuard::discard($h2['id'], 'tester', 'country')['blocked'] === null);
ck('fg: a block needs a valid value', !FormGuard::block('email', 'not-an-email', '', 'tester')['ok'] && !FormGuard::block('country', 'NGA', '', 'tester')['ok']
    && !FormGuard::block('phrase', 'abc', '', 'tester')['ok'] && !FormGuard::block('planet', 'mars', '', 'tester')['ok']);
$db->exec('DELETE FROM form_blocks'); $db->exec('DELETE FROM form_events');

/* Expiry, unblock and the 30-day keep. */
FormGuard::$ipOverride = '41.58.9.9';
FormGuard::block('email', 'gone@example.org', '', 'tester', '2020-01-01');
ck('fg: an ended block no longer applies', FormGuard::check('contact', ['email' => 'gone@example.org', 'text' => 'Hello again, a plain note.'])['verdict'] === 'pass');
$bid = FormGuard::block('email', 'temp@example.org', '', 'tester')['id'];
ck('fg: unblock lets the sender through', FormGuard::unblock($bid, 'tester')['ok']
    && FormGuard::check('contact', ['email' => 'temp@example.org', 'text' => 'Hello, a plain note.'])['verdict'] === 'pass');
$db->prepare("INSERT INTO form_events (form, verdict, ip, email, created_at) VALUES ('contact', 'pass', '9.9.9.9', 'old@example.org', ?)")->execute([gmdate('Y-m-d H:i:s', time() - 31 * 86400)]);
$db->prepare("INSERT INTO form_events (form, verdict, ip, email, created_at) VALUES ('contact', 'pass', '9.9.9.8', 'new@example.org', ?)")->execute([gmdate('Y-m-d H:i:s', time() - 29 * 86400)]);
FormGuard::prune();
ck('fg: prune removes decisions (and their IPs) older than 30 days, and keeps younger ones', (int) $db->query("SELECT COUNT(*) FROM form_events WHERE ip = '9.9.9.9'")->fetchColumn() === 0
    && (int) $db->query("SELECT COUNT(*) FROM form_events WHERE ip = '9.9.9.8'")->fetchColumn() === 1);
ck('fg: prune removes blocks that ended over a month ago', (int) $db->query("SELECT COUNT(*) FROM form_blocks WHERE value = 'gone@example.org'")->fetchColumn() === 0);
$cron = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
ck('fg: the daily cron prunes too, so a quiet site keeps its 30-day promise', str_contains($cron, 'FormGuard::prune()') && str_contains($cron, "'formguard_pruned'"));
$sg = (string) file_get_contents(AV_ROOT . '/safeguarding/index.php');
ck('fg: the safeguarding report is never put through the guard (ADR 0012)', !str_contains($sg, 'FormGuard'));

/* The 2026-12 contact-form wave: a link and a chat handle in the name, location and subject. */
FormGuard::$ipOverride = '192.0.2.' . random_int(1, 254);
$wave = FormGuard::check('contact', ['email' => 'lucas.' . bin2hex(random_bytes(3)) . '@hotmail.com', 'name' => 'New note from @sofi_chic: https://share.google/4NJAJWTquH3S0iJp3',
    'text' => 'Volunteering message long enough to count ' . bin2hex(random_bytes(4)), 'short' => ['location' => 'x', 'subject' => 'y']]);
ck('fg: a link in the name is a bot: dropped silently', $wave['verdict'] === 'blocked' && $wave['silent'] && str_contains(implode(' ', $wave['reasons']), 'one-line field'));
ck('fg: a bare domain or a chat handle in a name or subject is caught too',
   FormGuard::linkInShort(['name' => 'Sofia_ring is waiting: share.google/abc']) !== '' && FormGuard::linkInShort(['name' => 'Ada', 'short' => ['subject' => 'New ping from @sofi_wave: hi']]) !== '');
ck('fg: real names, places and subjects pass', FormGuard::linkInShort(['name' => 'Dr. Adaeze O. Nwosu-Bello', 'short' => ['location' => 'Ikeja, Lagos', 'subject' => 'Volunteering at the summer camp (Sat. 9am)']]) === '');
ck('fg: the contact form sends its location and subject as one-line fields', str_contains((string) file_get_contents(AV_ROOT . '/process-contact.php'), '\'short\' => [\'location\' => $location, \'subject\' => $subject]'));

FormGuard::$ipOverride = null; FormGuard::$countryOverride = null;
$db->exec('DELETE FROM form_blocks'); $db->exec('DELETE FROM form_events');
