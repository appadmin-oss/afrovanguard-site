<?php
/**
 * tests/botshield.test.php — automated scripts kept off the site (ADR 0041).
 *
 * Pinned: scanners are refused on any request; a post with no user agent or from a script
 * client is refused on a public page; browsers, GETs, search engines, signed or authorised
 * callers and the machine paths pass; an address on the block list cannot post anywhere
 * public; the browser proof is signed, expires and cannot be forged; FormGuard holds a form
 * sent with no proof and no timer, and lets one with both through; .htaccess carries the
 * same rules for what PHP never sees; the bootstrap runs the shield.
 */
declare(strict_types=1);

FormGuard::ensure();
$db = Database::pdo();
$browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
$req = static fn(string $m, string $uri, string $ua, array $more = []) => $more + ['REQUEST_METHOD' => $m, 'REQUEST_URI' => $uri, 'HTTP_USER_AGENT' => $ua, 'REMOTE_ADDR' => '198.51.100.9'];
FormGuard::$ipOverride = '198.51.100.' . random_int(10, 250);

/* ── Who is refused ── */
ck('shield: a scanner is refused even on a GET', (BotShield::decide($req('GET', '/', 'sqlmap/1.8#stable (https://sqlmap.org)'))['kind'] ?? '') === 'scanner');
ck('shield: a post with no user agent is refused', (BotShield::decide($req('POST', '/process-contact.php', ''))['kind'] ?? '') === 'script');
foreach (['curl/8.5.0', 'python-requests/2.31', 'Go-http-client/2.0', 'Mozilla/5.0 HeadlessChrome/120.0', 'axios/1.6.0', 'PostmanRuntime/7.36'] as $ua)
    ck("shield: a script client posting to a public page is refused ($ua)", (BotShield::decide($req('POST', '/process-contact.php', $ua))['kind'] ?? '') === 'script');

/* ── Who passes ── */
ck('shield: a browser posting a form passes', BotShield::decide($req('POST', '/testimonials/submit.php', $browser)) === null);
ck('shield: GET pages stay open to scripts and search engines', BotShield::decide($req('GET', '/people/', 'curl/8.5.0')) === null
   && BotShield::decide($req('GET', '/', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')) === null);
foreach (['/webhooks/google.php', '/integrations/ngg.php', '/tasks/cron.php', '/oauth/token', '/mcp', '/process-donation.php'] as $p)
    ck("shield: a machine path is never refused ($p)", BotShield::decide($req('POST', $p, 'Go-http-client/2.0')) === null);
ck('shield: a caller with a token passes', BotShield::decide($req('POST', '/admin/api.php?action=x', 'curl/8.5.0', ['HTTP_AUTHORIZATION' => 'Bearer abc'])) === null);
ck('shield: a signed caller passes', BotShield::decide($req('POST', '/somewhere.php', 'Go-http-client/2.0', ['HTTP_X_NGG_SIGNATURE' => 'sha256=ab'])) === null);
ck('shield: a look-alike path is not exempt', BotShield::decide($req('POST', '/webhooksx/evil.php', 'curl/8.5.0')) !== null
   && BotShield::decide($req('POST', '/process-contact.php?x=/webhooks/', 'curl/8.5.0')) !== null);

/* ── The block list counts everywhere ── */
$ip = '203.0.113.' . random_int(10, 250);
FormGuard::$ipOverride = $ip;
FormGuard::block('ip', $ip, 'test', 'system');
ck('shield: an address on the block list cannot post to any public page', (BotShield::decide($req('POST', '/people/ask.php', $browser))['kind'] ?? '') === 'blocked');
ck('shield: …but can still read the site', BotShield::decide($req('GET', '/people/', $browser)) === null);
$db->prepare("DELETE FROM form_blocks WHERE value = ?")->execute([$ip]);
FormGuard::$ipOverride = '198.51.100.' . random_int(10, 250);

/* ── The write cap is for anonymous callers, never for a browser holding its proof ── */
$keepIp = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '2001:db8::' . bin2hex(random_bytes(4)) . ':' . bin2hex(random_bytes(2));   /* a fresh bucket each run */
$capHit = null;
for ($i = 0; $i <= BotShield::POST_MAX && $capHit === null; $i++) $capHit = BotShield::decide($req('POST', '/process-contact.php', $browser), []);
ck('shield: past the cap an anonymous browser is refused', ($capHit['kind'] ?? '') === 'rate' && $i === BotShield::POST_MAX + 1);
ck('shield: …the same address with its browser proof is not', BotShield::decide($req('POST', '/process-contact.php', $browser), [BotShield::PASS_COOKIE => BotShield::passValue(time())]) === null);
ck('shield: …a forged proof does not count', (BotShield::decide($req('POST', '/process-contact.php', $browser), [BotShield::PASS_COOKIE => time() . '.' . str_repeat('a', 32)])['kind'] ?? '') === 'rate');
if ($keepIp === null) unset($_SERVER['REMOTE_ADDR']); else $_SERVER['REMOTE_ADDR'] = $keepIp;

/* ── Browser proof ── */
$v = BotShield::passValue();
ck('proof: a fresh pass is valid', BotShield::passValid($v));
ck('proof: a forged or altered pass is not', !BotShield::passValid(strtok($v, '.') . '.' . str_repeat('0', 32)) && !BotShield::passValid('hello') && !BotShield::passValid(''));
ck('proof: a pass expires after two weeks', !BotShield::passValid(BotShield::passValue(time() - BotShield::PASS_TTL - 60)));
ck('proof: a pass from the future is not valid', !BotShield::passValid(BotShield::passValue(time() + 3600)));

FormGuard::$web = true;
$text = 'I would love to volunteer with the summer programme this year ' . bin2hex(random_bytes(4));
unset($_COOKIE[BotShield::PASS_COOKIE]);
$bare = FormGuard::check('contact', ['email' => 'bare.' . bin2hex(random_bytes(3)) . '@example.org', 'name' => 'Ada Bare', 'text' => $text . ' a']);
ck('formguard: a form sent with no proof and no timer is held for a person, not sent', $bare['verdict'] === 'held' && $bare['silent']);
$_COOKIE[BotShield::PASS_COOKIE] = BotShield::passValue();
FormGuard::$ipOverride = '198.51.100.' . random_int(10, 250);
$good = FormGuard::check('contact', ['email' => 'good.' . bin2hex(random_bytes(3)) . '@example.org', 'name' => 'Ada Good', 'text' => $text . ' b', 'ms' => 42000]);
ck('formguard: a browser with the proof and the timer goes straight through', $good['verdict'] === 'pass');
unset($_COOKIE[BotShield::PASS_COOKIE]);
FormGuard::$web = null;

/* ── Wiring ── */
$ht = (string) file_get_contents(AV_ROOT . '/.htaccess');
ck('wiring: .htaccess refuses scanners and script posts for what PHP never sees', str_contains($ht, 'sqlmap|nikto') && str_contains($ht, 'go-http-client') && str_contains($ht, 'RewriteCond %{REQUEST_METHOD} ^(POST|PUT|PATCH|DELETE)$'));
ck('wiring: .htaccess lets the same machine paths through', str_contains($ht, '!^/(webhooks|integrations|tasks|workers|oauth|api|apps-script|deploy)/'));
ck('wiring: the bootstrap runs the shield last', str_ends_with(rtrim((string) file_get_contents(AV_ROOT . '/lib/bootstrap.php')), 'BotShield::guard();'));
$sh = (string) file_get_contents(AV_ROOT . '/shield.php');
ck('wiring: shield.php gives the proof and is never cached by a proxy', str_contains($sh, 'BotShield::issuePass()') && str_contains($sh, 'no-store') && !str_contains($sh, 'public, max-age'));
ck('wiring: every public page fetches the proof', str_contains((string) file_get_contents(AV_ROOT . '/assets/site/avh.js'), "fetch('/shield.php'"));

FormGuard::$ipOverride = null;
