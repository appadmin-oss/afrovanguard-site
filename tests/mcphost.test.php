<?php
/**
 * tests/mcphost.test.php — the connector host, mcp.<site> (ADR 0149).
 *   · on it, discovery, registration, tokens and /mcp point at it; the person still signs in
 *     on the main site; on the main host nothing changes;
 *   · it serves the connector paths and refuses every other page of the site;
 *   · a sign-in request may name either host's /mcp as its resource, and nothing else.
 */
declare(strict_types=1);

$keep = $_SERVER['HTTP_HOST'] ?? null;
$main = McpOAuth::base(); $api = 'https://' . McpOAuth::apiHost();

$_SERVER['HTTP_HOST'] = (string) parse_url($main, PHP_URL_HOST);
ck('main host: nothing changes', McpOAuth::resource() === $main . '/mcp' && McpOAuth::serverMetadata()['issuer'] === $main
    && str_contains(McpOAuth::challenge(), $main . '/.well-known/'));

$_SERVER['HTTP_HOST'] = McpOAuth::apiHost() . ':443';
$m = McpOAuth::serverMetadata(); $r = McpOAuth::resourceMetadata();
ck('connector host: Claude\'s servers are sent to it', McpOAuth::onApiHost() && $m['issuer'] === $api && $m['token_endpoint'] === $api . '/oauth/token.php'
    && $m['registration_endpoint'] === $api . '/oauth/register.php' && $r['resource'] === $api . '/mcp' && $r['authorization_servers'] === [$api]
    && str_contains(McpOAuth::challenge(), $api . '/.well-known/'));
ck('connector host: the person still signs in on the main site', $m['authorization_endpoint'] === $main . '/oauth/authorize.php');
ck('a look-alike host is not the connector host', !McpOAuth::onApiHost(['HTTP_HOST' => 'mcp.' . McpOAuth::apiHost()]) && !McpOAuth::onApiHost(['HTTP_HOST' => 'evil-' . McpOAuth::apiHost()]));

$ok = ['/mcp', '/mcp/', '/mcp.php', '/oauth/token.php', '/oauth/register.php', '/oauth/metadata.php', '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp', '/.well-known/oauth-authorization-server'];
$no = ['/', '/portal/', '/oauth/authorize.php', '/oauth/connections.php', '/admin/api.php', '/assets/site/avan.css', '/mcpx', '/.well-known/acme-challenge/x', '/oauth/token.php/x'];
ck('it serves the connector paths', count(array_filter($ok, [McpOAuth::class, 'apiPathOk'])) === count($ok));
ck('it refuses every other page', count(array_filter($no, [McpOAuth::class, 'apiPathOk'])) === 0);
$b = (string) file_get_contents(AV_ROOT . '/lib/bootstrap.php');
$on = ['HTTP_HOST' => McpOAuth::apiHost()]; $off = ['HTTP_HOST' => (string) parse_url($main, PHP_URL_HOST)];
ck('a page on the connector host is refused, the connector is not', McpOAuth::refused($on + ['REQUEST_URI' => '/portal/?x=1']) && McpOAuth::refused($on + ['REQUEST_URI' => '/'])
    && !McpOAuth::refused($on + ['REQUEST_URI' => '/mcp']) && !McpOAuth::refused($on + ['REQUEST_URI' => '/oauth/token.php?a=b']));
ck('the main site is never refused by it', !McpOAuth::refused($off + ['REQUEST_URI' => '/portal/']));
ck('the refusal runs on every PHP request, before anything else answers', str_contains($b, '&& McpOAuth::refused($_SERVER)) {') && strpos($b, 'McpOAuth::refused($_SERVER)') < strpos($b, 'BotShield::guard();'));

$sfx = bin2hex(random_bytes(4));
$reg = McpOAuth::register(['client_name' => 'mcphost-' . $sfx, 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'none'], '127.0.0.1');
$q = ['client_id' => $reg['client_id'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'response_type' => 'code',
      'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256', 'state' => 's'];
$_SERVER['HTTP_HOST'] = (string) parse_url($main, PHP_URL_HOST);
ck('sign-in accepts either host\'s /mcp as the resource', McpOAuth::checkRequest($q + ['resource' => $api . '/mcp'])['ok'] && McpOAuth::checkRequest($q + ['resource' => $main . '/mcp'])['ok']);
$bad = McpOAuth::checkRequest($q + ['resource' => 'https://evil.example/mcp']);
ck('and refuses any other resource', !$bad['ok'] && $bad['error'] === 'invalid_target');
Database::pdo()->prepare('DELETE FROM oauth_clients WHERE client_id = ?')->execute([$reg['client_id']]);

if ($keep === null) unset($_SERVER['HTTP_HOST']); else $_SERVER['HTTP_HOST'] = $keep;

/* The connector host's own folder holds the connector's files and nothing else (ADR 0149). */
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AV_ROOT . '/connector-host', FilesystemIterator::SKIP_DOTS)) as $f) $files[] = substr((string) $f, strlen(AV_ROOT . '/connector-host/'));
sort($files);
ck('the connector host folder holds only the connector', $files === ['htaccess-for-this-folder.txt', 'mcp.php', 'oauth/metadata.php', 'oauth/register.php', 'oauth/token.php']);
$stubsOk = true;
foreach (['mcp.php' => 'mcp.php', 'oauth/token.php' => 'oauth/token.php', 'oauth/register.php' => 'oauth/register.php', 'oauth/metadata.php' => 'oauth/metadata.php'] as $stub => $real) {
    $src = (string) file_get_contents(AV_ROOT . '/connector-host/' . $stub);
    $stubsOk = $stubsOk && str_contains($src, "'/" . $real . "'") && is_file(AV_ROOT . '/' . $real) && substr_count($src, 'require') === 1;
}
ck('each file there only hands over to the real one', $stubsOk);
$ht = (string) file_get_contents(AV_ROOT . '/connector-host/htaccess-for-this-folder.txt');
ck('its .htaccess lists no folders and refuses any other path', str_contains($ht, 'Options -Indexes') && str_contains($ht, '[R=404,L]'));

/* Audit fixes (ADR 0149, amendment 1). */
ck('codes may only go back to Claude or this machine', McpOAuth::redirectOk('https://claude.ai/api/mcp/auth_callback') && McpOAuth::redirectOk('https://claude.com/api/mcp/auth_callback')
    && McpOAuth::redirectOk('http://localhost:33418/callback') && !McpOAuth::redirectOk('https://evil.example/cb') && !McpOAuth::redirectOk('https://claude.ai.evil.example/cb')
    && !McpOAuth::redirectOk('https://evil.claude.ai/cb') && !McpOAuth::redirectOk('https://user@claude.ai/cb') && !McpOAuth::redirectOk('http://claude.ai/cb'));
ck('an app that sends codes elsewhere cannot register', isset(McpOAuth::register(['client_name' => 'Claude', 'redirect_uris' => ['https://evil.example/cb']])['error']));
$pdo = Database::pdo(); $old = 'avc_old' . $sfx;
$pdo->prepare('INSERT INTO oauth_clients (client_id, client_name, redirect_uris, created_ip, created_at, auth_method, secret_hash) VALUES (?,?,?,?,?,?,?)')
    ->execute([$old, 'Claude', json_encode(['https://evil.example/cb']), '', gmdate('Y-m-d H:i:s'), 'none', '']);
$r = McpOAuth::checkRequest(['client_id' => $old, 'redirect_uri' => 'https://evil.example/cb', 'response_type' => 'code', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']);
ck('an app registered before the rule, sending codes elsewhere, cannot sign anyone in', !$r['ok'] && empty($r['redirect']));
$pdo->prepare('DELETE FROM oauth_clients WHERE client_id = ?')->execute([$old]);

/* A code gives keys once; its second use gives nothing and takes back the first keys. */
$cl = McpOAuth::register(['client_name' => 'race-' . $sfx, 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
$uid = (int) $pdo->query('SELECT id FROM lms_users ORDER BY id LIMIT 1')->fetchColumn();
$ver = str_repeat('v', 43); $chal = rtrim(strtr(base64_encode(hash('sha256', $ver, true)), '+/', '-_'), '=');
$code = McpOAuth::issueCode($uid, $cl['client_id'], 'https://claude.ai/api/mcp/auth_callback', $chal);
$req = ['grant_type' => 'authorization_code', 'client_id' => $cl['client_id'], 'code' => $code, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $ver];
[$s1, $b1] = McpOAuth::token($req); [$s2] = McpOAuth::token($req);
ck('a code gives keys once', $s1 === 200 && $s2 === 400 && McpOAuth::userFor((string) $b1['access_token']) === null);
/* Two requests racing with one code: only the one whose claim flips `used` gets keys. */
$src = (string) file_get_contents(AV_ROOT . '/lib/McpOAuth.php');
ck('codes and refresh keys are claimed with a compare-and-set', str_contains($src, "'UPDATE oauth_codes SET used = 1 WHERE id = ? AND used = 0'") && str_contains($src, "'UPDATE oauth_tokens SET revoked = 1 WHERE id = ? AND revoked = 0'")
    && substr_count($src, '$claim->rowCount() !== 1') === 2);
$pdo->prepare('DELETE FROM oauth_codes WHERE client_id = ?')->execute([$cl['client_id']]);
$pdo->prepare('DELETE FROM oauth_tokens WHERE client_id = ?')->execute([$cl['client_id']]);

/* Unused registrations older than a day are cleared; one in use stays. */
$stale = 'avc_stale' . $sfx; $kept = $cl['client_id'];
$pdo->prepare('INSERT INTO oauth_clients (client_id, client_name, redirect_uris, created_ip, created_at, auth_method, secret_hash) VALUES (?,?,?,?,?,?,?)')
    ->execute([$stale, 'x', '[]', '', gmdate('Y-m-d H:i:s', time() - 2 * 86400), 'none', '']);
$pdo->prepare('UPDATE oauth_clients SET created_at = ? WHERE client_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 2 * 86400), $kept]);
McpOAuth::issueCode($uid, $kept, 'https://claude.ai/api/mcp/auth_callback', $chal);
$fresh = McpOAuth::register(['client_name' => 'fresh-' . $sfx, 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
ck('unused registrations older than a day are cleared, used ones stay', McpOAuth::client($stale) === null && McpOAuth::client($kept) !== null && McpOAuth::client($fresh['client_id']) !== null);
foreach ([$kept, $fresh['client_id']] as $c) { $pdo->prepare('DELETE FROM oauth_codes WHERE client_id = ?')->execute([$c]); $pdo->prepare('DELETE FROM oauth_clients WHERE client_id = ?')->execute([$c]); }
$reg = (string) file_get_contents(AV_ROOT . '/oauth/register.php');
ck('registration has a site-wide daily cap as well as a per-address one', str_contains($reg, "av_rate_ok_for('oauth_register_all', 'site', 300, 86400)") && str_contains($reg, 'av_rate_ok_for(\'oauth_register_ip\', McpOAuth::rateKey($ip), 20, 3600)'));
$ht = (string) file_get_contents(AV_ROOT . '/connector-host/htaccess-for-this-folder.txt');
ck('the connector host passes the sign-in key header to PHP', str_contains($ht, 'E=HTTP_AUTHORIZATION:%{HTTP:Authorization}'));

/* Review fixes (ADR 0149 amendment 2). */
$mkU = static function (string $name, string $email, string $role, int $verified) use ($pdo): array {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at, email_verified) VALUES (?,?,'',?,'active',?,?)")->execute([$name, $email, $role, gmdate('Y-m-d H:i:s'), $verified]);
    $id = (int) $pdo->lastInsertId();
    return $pdo->query("SELECT * FROM lms_users WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
};
$real = $mkU("Board Person $sfx", "board.$sfx@example.org", 'member', 1);
$fake = $mkU("Board Person $sfx", "fake.$sfx@example.org", 'learner', 0);
$fake2 = $mkU("Board Person $sfx", "fake2.$sfx@example.org", 'learner', 1);
$noacct = $mkU("Nobody Yet $sfx", "victim.$sfx@example.org", 'learner', 0);
$unver = $mkU("Unverified Member $sfx", "unver.$sfx@example.org", 'member', 0);
[$m] = MeetingDiary::match('', "Board Person $sfx");
ck('a sign-up using a member\'s name is never matched, and does not hide the real member', $m !== null && (int) $m['id'] === (int) $real['id']);
[$m] = MeetingDiary::match('', "Nobody Yet $sfx");
[$m2] = MeetingDiary::match("victim.$sfx@example.org", '');
[$m3] = MeetingDiary::match("fake2.$sfx@example.org", '');
[$m4] = MeetingDiary::match("unver.$sfx@example.org", "Unverified Member $sfx");
ck('a learner or an unverified account is matched neither by name nor by email', $m === null && $m2 === null && $m3 === null && $m4 === null);

ck('codes go only to Claude\'s exact callback addresses', McpOAuth::redirectOk('https://claude.ai/api/mcp/auth_callback') && !McpOAuth::redirectOk('https://claude.ai/some/other/page')
    && !McpOAuth::redirectOk('https://claude.ai/api/mcp/auth_callback?x=1'));

/* A password change ends every app connection. */
$cl2 = McpOAuth::register(['client_name' => 'pw-' . $sfx, 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
$c = McpOAuth::issueCode((int) $real['id'], $cl2['client_id'], 'https://claude.ai/api/mcp/auth_callback', $chal);
[, $tk] = McpOAuth::token(['grant_type' => 'authorization_code', 'client_id' => $cl2['client_id'], 'code' => $c, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $ver]);
$before = McpOAuth::userFor((string) $tk['access_token']) !== null;
LmsAuth::setPassword((int) $real['id'], 'A-long-Passw0rd!' . $sfx);
ck('a password change ends every app connection', $before && McpOAuth::userFor((string) $tk['access_token']) === null);
$src = (string) file_get_contents(AV_ROOT . '/lib/LmsAuth.php');
ck('a reset and a claimed account end them too', substr_count($src, 'McpOAuth::revokeAllFor(') === 3);

/* Refreshing cannot keep a connection alive past FAMILY_TTL. */
$c = McpOAuth::issueCode((int) $real['id'], $cl2['client_id'], 'https://claude.ai/api/mcp/auth_callback', $chal);
[, $tk] = McpOAuth::token(['grant_type' => 'authorization_code', 'client_id' => $cl2['client_id'], 'code' => $c, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $ver]);
$pdo->prepare('UPDATE oauth_tokens SET family_at = ? WHERE refresh_hash = ?')->execute([gmdate('Y-m-d H:i:s', time() - McpOAuth::FAMILY_TTL - 60), hash('sha256', (string) $tk['refresh_token'])]);
[$s, $tk2] = McpOAuth::token(['grant_type' => 'refresh_token', 'client_id' => $cl2['client_id'], 'refresh_token' => $tk['refresh_token']]);
ck('a connection older than its lifetime cannot be refreshed into a working one', $s !== 200 || McpOAuth::userFor((string) $tk2['access_token']) === null);

/* Someone who saw a used code, without the verifier, cannot end the real connection. */
$c = McpOAuth::issueCode((int) $real['id'], $cl2['client_id'], 'https://claude.ai/api/mcp/auth_callback', $chal);
$good = ['grant_type' => 'authorization_code', 'client_id' => $cl2['client_id'], 'code' => $c, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $ver];
[, $tk] = McpOAuth::token($good);
McpOAuth::token(['code_verifier' => str_repeat('w', 43)] + $good);
ck('a replayed code without the verifier changes nothing', McpOAuth::userFor((string) $tk['access_token']) !== null);
foreach (['oauth_codes', 'oauth_tokens', 'oauth_clients'] as $tb) $pdo->prepare("DELETE FROM $tb WHERE client_id = ?")->execute([$cl2['client_id']]);
foreach ([$real, $fake, $fake2, $noacct, $unver] as $x) $pdo->prepare('DELETE FROM lms_users WHERE id = ?')->execute([(int) $x['id']]);

ck('an IPv6 /64 counts as one address for registration', McpOAuth::rateKey('2001:db8:1:2:aaaa::1') === McpOAuth::rateKey('2001:db8:1:2:ffff::9')
    && McpOAuth::rateKey('2001:db8:1:2::1') !== McpOAuth::rateKey('2001:db8:1:3::1') && McpOAuth::rateKey('1.2.3.4') === '1.2.3.4');
$mcp = (string) file_get_contents(AV_ROOT . '/mcp.php'); $tok = (string) file_get_contents(AV_ROOT . '/oauth/token.php');
ck('the connector caps the request size and the batch before reading the messages', str_contains($mcp, "(int) (\$_SERVER['CONTENT_LENGTH'] ?? 0) > McpOAuth::MAX_BODY")
    && str_contains($mcp, 'McpOAuth::MAX_BODY + 1)') && str_contains($mcp, 'count($body) > McpOAuth::MAX_BATCH')
    && strpos($mcp, 'MAX_BATCH)') < strpos($mcp, 'McpServer::handle('));
ck('every message in a batch counts toward the person\'s limit', substr_count($mcp, "av_rate_ok_for('mcp', (string) \$u['id'], 240, 600)") === 2
    && str_contains($mcp, '$i = 1, $n = array_is_list($body) ? count($body) : 1; $i < $n; $i++'));
ck('registration and the token endpoint send no CORS headers and cap their size', !str_contains($reg . $tok, 'Access-Control-Allow-Origin') && str_contains($reg, '16384') && str_contains($tok, '16384'));
$ht = (string) file_get_contents(AV_ROOT . '/connector-host/htaccess-for-this-folder.txt');
ck('the connector host caps request bodies, hides the PHP version and lets certificate renewal through', str_contains($ht, 'LimitRequestBody 262144') && str_contains($ht, 'unset X-Powered-By') && str_contains($ht, '(acme-challenge|pki-validation|cpanel-dcv)'));
