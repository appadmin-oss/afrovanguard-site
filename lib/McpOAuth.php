<?php
/**
 * lib/McpOAuth.php — the site as an OAuth 2.1 authorization server, so a person
 * can connect Claude (or any MCP client) to their own account (ADR 0024).
 *
 * What a custom connector in Claude needs, and nothing more:
 *   · metadata         /.well-known/oauth-protected-resource (RFC 9728) names this
 *                      site as the authorization server; /.well-known/oauth-
 *                      authorization-server (RFC 8414) lists the endpoints below.
 *   · registration     /oauth/register.php (RFC 7591). Public clients only: no
 *                      client secret, PKCE instead. Redirects must be https (or
 *                      http on localhost, for desktop clients).
 *   · authorization    /oauth/authorize.php. The person signs in to the site as
 *                      usual, sees which app is asking and where it will send
 *                      them, and allows it. Code flow with PKCE S256 only.
 *   · token            /oauth/token.php. authorization_code and refresh_token.
 *                      Access tokens last an hour; refresh tokens 60 days and are
 *                      rotated on every use (an old one, replayed, revokes the set).
 *
 * Tokens are random, shown once, and stored as SHA-256 hashes. A token acts as
 * the person who allowed it, with the one scope this server grants,
 * "meetings:write"; every endpoint still checks that person's role itself
 * (MeetingDiary::canPost), so a token is never more than its person.
 */
declare(strict_types=1);

final class McpOAuth
{
    public const SCOPE = 'meetings:write';
    public const ACCESS_TTL = 3600;
    public const REFRESH_TTL = 60 * 86400;
    public const CODE_TTL = 300;

    private static bool $ready = false;

    /** How a client proves itself at the token endpoint (ADR 0138). PKCE is required whichever it uses. */
    public const AUTH_METHODS = ['none', 'client_secret_post', 'client_secret_basic'];
    /**
     * Where a sign-in may send its code (ADR 0149 audit): Claude's own callback addresses, exactly, or this
     * machine (Claude Code, Claude Desktop). An app registered with any other return address
     * could be named "Claude" and phish a member into handing its code to someone else.
     */
    public const REDIRECT_URIS = ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'];
    /** However long a connection is kept refreshed, it ends this long after the person allowed it, and they allow it again. */
    public const FAMILY_TTL = 180 * 86400;
    /** The largest request the connector reads, and the most messages in one batch. */
    public const MAX_BODY = 262144;
    public const MAX_BATCH = 10;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        Database::execSchema(Database::pdo(), "
        CREATE TABLE IF NOT EXISTS oauth_clients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client_id VARCHAR(64) NOT NULL DEFAULT '',
            client_name VARCHAR(120) NOT NULL DEFAULT '',
            redirect_uris TEXT NOT NULL DEFAULT '',
            created_ip VARCHAR(64) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE UNIQUE INDEX IF NOT EXISTS uq_oauth_clients ON oauth_clients(client_id);
        CREATE TABLE IF NOT EXISTS oauth_codes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code_hash VARCHAR(64) NOT NULL DEFAULT '',
            client_id VARCHAR(64) NOT NULL DEFAULT '',
            user_id INTEGER NOT NULL DEFAULT 0,
            redirect_uri TEXT NOT NULL DEFAULT '',
            code_challenge VARCHAR(128) NOT NULL DEFAULT '',
            scope VARCHAR(120) NOT NULL DEFAULT '',
            used INTEGER NOT NULL DEFAULT 0,
            expires_at VARCHAR(32) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE UNIQUE INDEX IF NOT EXISTS uq_oauth_codes ON oauth_codes(code_hash);
        CREATE TABLE IF NOT EXISTS oauth_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            access_hash VARCHAR(64) NOT NULL DEFAULT '',
            refresh_hash VARCHAR(64) NOT NULL DEFAULT '',
            client_id VARCHAR(64) NOT NULL DEFAULT '',
            user_id INTEGER NOT NULL DEFAULT 0,
            scope VARCHAR(120) NOT NULL DEFAULT '',
            access_expires VARCHAR(32) NOT NULL DEFAULT '',
            refresh_expires VARCHAR(32) NOT NULL DEFAULT '',
            revoked INTEGER NOT NULL DEFAULT 0,
            last_used VARCHAR(32) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            family_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_oauth_tokens_access ON oauth_tokens(access_hash);
        CREATE INDEX IF NOT EXISTS idx_oauth_tokens_refresh ON oauth_tokens(refresh_hash);
        ");
        /* Confidential clients (ADR 0138): Claude registers with a secret. Only its hash is kept. */
        foreach (['auth_method' => "VARCHAR(24) NOT NULL DEFAULT 'none'", 'secret_hash' => "VARCHAR(64) NOT NULL DEFAULT ''"] as $c => $decl) {
            try { if (!Database::columnExists('oauth_clients', $c)) Database::execSchema(Database::pdo(), "ALTER TABLE oauth_clients ADD COLUMN $c $decl"); } catch (Throwable $e) {}
        }
        /* When the person allowed the connection; refreshing never moves it (ADR 0149 amendment 2, migration 0079). */
        try { if (!Database::columnExists('oauth_tokens', 'family_at')) Database::execSchema(Database::pdo(), "ALTER TABLE oauth_tokens ADD COLUMN family_at VARCHAR(32) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
    }

    public static function base(): string { return rtrim(defined('SITE_URL') ? SITE_URL : 'https://afrovanguard.org.ng', '/'); }

    /**
     * The connector's own host, mcp.<site> (ADR 0149). The shared host's ModSecurity drops
     * every request from Claude's servers (user agent python-httpx), so it is switched off
     * for this subdomain only. Claude's servers call it (discovery, registration, tokens,
     * /mcp); a person's browser still signs in on the main site, where their session is.
     * Nothing else of the site answers on it (apiPathOk, lib/bootstrap.php, .htaccess).
     */
    public static function apiHost(): string { return 'mcp.' . strtolower((string) parse_url(self::base(), PHP_URL_HOST)); }
    public static function onApiHost(?array $srv = null): bool
    {
        $host = strtolower((string) preg_replace('/:\d+$/', '', (string) (($srv ?? $_SERVER)['HTTP_HOST'] ?? '')));
        return $host !== '' && $host === self::apiHost();
    }
    /** Where Claude's servers reach us: the connector host when this request came to it, else the main site. */
    public static function apiBase(?array $srv = null): string { return self::onApiHost($srv) ? 'https://' . self::apiHost() : self::base(); }
    /** The only paths the connector host serves. */
    public static function apiPathOk(string $path): bool
    {
        return (bool) preg_match('~^/(mcp/?|mcp\.php|oauth/(token|register|metadata)\.php|\.well-known/oauth-(authorization-server|protected-resource)(/mcp)?)$~', $path);
    }
    /** Whether to refuse this request: it came to the connector host for anything but the connector. */
    public static function refused(array $srv): bool
    {
        return self::onApiHost($srv) && !self::apiPathOk((string) parse_url((string) ($srv['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
    }
    public static function resource(): string { return self::apiBase() . '/mcp'; }

    /** RFC 8414. */
    public static function serverMetadata(): array
    {
        $b = self::apiBase();
        return [
            'issuer' => $b,
            'authorization_endpoint' => self::base() . '/oauth/authorize.php', // the person signs in on the main site
            'token_endpoint' => $b . '/oauth/token.php',
            'registration_endpoint' => $b . '/oauth/register.php',
            'scopes_supported' => [self::SCOPE],
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => self::AUTH_METHODS,
        ];
    }

    /** RFC 9728. */
    public static function resourceMetadata(): array
    {
        return ['resource' => self::resource(), 'authorization_servers' => [self::apiBase()],
                'scopes_supported' => [self::SCOPE], 'bearer_methods_supported' => ['header'],
                'resource_name' => 'Afrovanguard meeting diaries'];
    }

    private static function now(?int $t = null): string { return gmdate('Y-m-d H:i:s', $t ?? time()); }
    private static function hash(string $s): string { return hash('sha256', $s); }

    /* ── Registration ─────────────────────────────────────────────────────── */

    public static function redirectOk(string $uri): bool
    {
        if (strlen($uri) > 500 || !filter_var($uri, FILTER_VALIDATE_URL) || str_contains($uri, '#')) return false;
        $p = parse_url($uri);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower((string) ($p['host'] ?? ''));
        if (isset($p['user']) || isset($p['pass'])) return false;
        if ($scheme === 'https') return in_array($uri, self::REDIRECT_URIS, true);
        return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** RFC 7591. Returns the response body, or ['error', 'error_description']. */
    public static function register(array $in, string $ip = ''): array
    {
        self::ensure();
        $uris = array_values(array_filter(array_map('strval', (array) ($in['redirect_uris'] ?? []))));
        if (!$uris || count($uris) > 10) return ['error' => 'invalid_redirect_uri', 'error_description' => 'Give between one and ten redirect_uris.'];
        foreach ($uris as $u) if (!self::redirectOk($u)) return ['error' => 'invalid_redirect_uri', 'error_description' => 'Each redirect URI must be https (or http on localhost).'];
        $method = (string) ($in['token_endpoint_auth_method'] ?? 'none');
        if (!in_array($method, self::AUTH_METHODS, true)) return ['error' => 'invalid_client_metadata', 'error_description' => 'token_endpoint_auth_method must be one of: ' . implode(', ', self::AUTH_METHODS) . '.'];
        $name = trim(mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($in['client_name'] ?? 'An app')), 0, 120)) ?: 'An app';
        /* Registrations nobody ever signed in with are cleared after a day, so a flood cannot pile up. */
        Database::pdo()->prepare('DELETE FROM oauth_clients WHERE created_at < ? AND client_id NOT IN (SELECT client_id FROM oauth_codes) AND client_id NOT IN (SELECT client_id FROM oauth_tokens)')
            ->execute([self::now(time() - 86400)]);
        $id = 'avc_' . bin2hex(random_bytes(16));
        $secret = $method === 'none' ? '' : 'avs_' . bin2hex(random_bytes(32));
        Database::pdo()->prepare('INSERT INTO oauth_clients (client_id, client_name, redirect_uris, created_ip, created_at, auth_method, secret_hash) VALUES (?,?,?,?,?,?,?)')
            ->execute([$id, $name, json_encode($uris, JSON_UNESCAPED_SLASHES), mb_substr($ip, 0, 64), self::now(), $method, $secret === '' ? '' : hash('sha256', $secret)]);
        return ['client_id' => $id, 'client_id_issued_at' => time(), 'client_name' => $name, 'redirect_uris' => $uris,
                'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => $method]
             + ($secret === '' ? [] : ['client_secret' => $secret, 'client_secret_expires_at' => 0]);
    }

    public static function client(string $clientId): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM oauth_clients WHERE client_id = ?');
        $st->execute([$clientId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $r['redirect_uris'] = (array) json_decode((string) $r['redirect_uris'], true);
        return $r;
    }

    /* ── Authorization ────────────────────────────────────────────────────── */

    /**
     * Check an authorization request before showing the consent screen.
     * Returns ['ok' => true, client, redirect_uri, state, challenge] or
     * ['ok' => false, 'error', 'redirect' => bool] (redirect: may the error go back to the client).
     */
    public static function checkRequest(array $q): array
    {
        $client = self::client((string) ($q['client_id'] ?? ''));
        if (!$client) return ['ok' => false, 'error' => 'This app is not registered here. Remove the connector and add it again.', 'redirect' => false];
        $redirect = (string) ($q['redirect_uri'] ?? '');
        if (!in_array($redirect, $client['redirect_uris'], true)) return ['ok' => false, 'error' => 'The app asked to send you somewhere it did not register.', 'redirect' => false];
        if (!self::redirectOk($redirect)) return ['ok' => false, 'error' => 'This app sends you somewhere other than Claude. Only Claude can connect here.', 'redirect' => false];
        $base = ['client' => $client, 'redirect_uri' => $redirect, 'state' => (string) ($q['state'] ?? '')];
        if ((string) ($q['response_type'] ?? '') !== 'code') return ['ok' => false, 'error' => 'unsupported_response_type', 'redirect' => true] + $base;
        $challenge = (string) ($q['code_challenge'] ?? '');
        if ((string) ($q['code_challenge_method'] ?? '') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) return ['ok' => false, 'error' => 'invalid_request', 'redirect' => true] + $base;
        $res = (string) ($q['resource'] ?? '');
        $api = 'https://' . self::apiHost();
        if ($res !== '' && !in_array(rtrim($res, '/'), [self::base() . '/mcp', self::base(), $api . '/mcp', $api], true)) return ['ok' => false, 'error' => 'invalid_target', 'redirect' => true] + $base;
        return ['ok' => true, 'challenge' => $challenge] + $base;
    }

    /** The person allowed it: a one-use code, back to the client. */
    public static function issueCode(int $userId, string $clientId, string $redirect, string $challenge): string
    {
        self::ensure();
        $code = bin2hex(random_bytes(24));
        Database::pdo()->prepare('INSERT INTO oauth_codes (code_hash, client_id, user_id, redirect_uri, code_challenge, scope, used, expires_at, created_at) VALUES (?,?,?,?,?,?,0,?,?)')
            ->execute([self::hash($code), $clientId, $userId, $redirect, $challenge, self::SCOPE, self::now(time() + self::CODE_TTL), self::now()]);
        return $code;
    }

    public static function redirectWith(string $redirect, array $params): string
    {
        return $redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($params);
    }

    /* ── Token ────────────────────────────────────────────────────────────── */

    /** The token endpoint. Returns [http status, body]. */
    public static function token(array $in): array
    {
        self::ensure();
        $grant = (string) ($in['grant_type'] ?? '');
        /* A confidential client may send its id and secret in an HTTP Basic header instead of the body (RFC 6749 2.3.1). */
        $basic = (string) ($in['_basic'] ?? '');
        $bId = ''; $bSecret = '';
        if ($basic !== '' && ($raw = base64_decode($basic, true)) !== false && str_contains($raw, ':')) {
            [$bId, $bSecret] = array_map('rawurldecode', explode(':', $raw, 2));
        }
        $clientId = (string) ($in['client_id'] ?? '') ?: $bId;
        $client = self::client($clientId);
        if (!$client) return [401, ['error' => 'invalid_client']];
        if (($client['auth_method'] ?? 'none') !== 'none') {
            $given = (string) ($in['client_secret'] ?? '') ?: $bSecret;
            if ($given === '' || ($bId !== '' && $bId !== $clientId) || !hash_equals((string) $client['secret_hash'], hash('sha256', $given))) return [401, ['error' => 'invalid_client']];
        }
        $pdo = Database::pdo();

        if ($grant === 'authorization_code') {
            $st = $pdo->prepare('SELECT * FROM oauth_codes WHERE code_hash = ?');
            $st->execute([self::hash((string) ($in['code'] ?? ''))]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if (!$c || $c['client_id'] !== $clientId || $c['expires_at'] < self::now()) return [400, ['error' => 'invalid_grant']];
            /* The return address and the PKCE verifier first: only the app that asked for the code can do anything with it, a second use included. */
            if ((string) ($in['redirect_uri'] ?? '') !== $c['redirect_uri']) return [400, ['error' => 'invalid_grant']];
            $verifier = (string) ($in['code_verifier'] ?? '');
            $want = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) || !hash_equals((string) $c['code_challenge'], $want)) return [400, ['error' => 'invalid_grant', 'error_description' => 'PKCE check failed.']];
            if ((int) $c['used'] === 1) {
                /* A code used twice: someone has a copy. Revoke what the first use gave. */
                $pdo->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE client_id = ? AND user_id = ? AND created_at >= ?')->execute([$clientId, (int) $c['user_id'], (string) $c['created_at']]);
                return [400, ['error' => 'invalid_grant']];
            }
            /* Claimed with a compare-and-set: two requests racing with one code get one set of keys. */
            $claim = $pdo->prepare('UPDATE oauth_codes SET used = 1 WHERE id = ? AND used = 0');
            $claim->execute([(int) $c['id']]);
            if ($claim->rowCount() !== 1) return [400, ['error' => 'invalid_grant']];
            return [200, self::mint($clientId, (int) $c['user_id'], (string) $c['scope'], self::now())];
        }

        if ($grant === 'refresh_token') {
            $st = $pdo->prepare('SELECT * FROM oauth_tokens WHERE refresh_hash = ?');
            $st->execute([self::hash((string) ($in['refresh_token'] ?? ''))]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
            if (!$t || $t['client_id'] !== $clientId || $t['refresh_expires'] < self::now()) return [400, ['error' => 'invalid_grant']];
            $family = (string) (($t['family_at'] ?? '') ?: $t['created_at']);
            if ((int) $t['revoked'] === 1) {
                /* A rotated refresh token came back: revoke the person's tokens for this client. */
                $pdo->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE client_id = ? AND user_id = ?')->execute([$clientId, (int) $t['user_id']]);
                return [400, ['error' => 'invalid_grant']];
            }
            $claim = $pdo->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE id = ? AND revoked = 0');
            $claim->execute([(int) $t['id']]);
            if ($claim->rowCount() !== 1) return [400, ['error' => 'invalid_grant']];
            return [200, self::mint($clientId, (int) $t['user_id'], (string) $t['scope'], $family)];
        }
        return [400, ['error' => 'unsupported_grant_type']];
    }

    private static function mint(string $clientId, int $userId, string $scope, string $familyAt): array
    {
        $access = 'avat_' . bin2hex(random_bytes(24));
        $refresh = 'avrt_' . bin2hex(random_bytes(24));
        $end = min(time() + self::REFRESH_TTL, (int) strtotime($familyAt . ' UTC') + self::FAMILY_TTL);
        Database::pdo()->prepare('INSERT INTO oauth_tokens (access_hash, refresh_hash, client_id, user_id, scope, access_expires, refresh_expires, revoked, created_at, family_at) VALUES (?,?,?,?,?,?,?,0,?,?)')
            ->execute([self::hash($access), self::hash($refresh), $clientId, $userId, $scope, self::now(min(time() + self::ACCESS_TTL, $end)), self::now($end), self::now(), $familyAt]);
        return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => $scope];
    }

    /* ── Using a token ────────────────────────────────────────────────────── */

    /** The bearer token on this request, from whichever header the server passed it in. */
    public static function bearer(): string
    {
        $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($h === '' && function_exists('getallheaders')) foreach ((array) getallheaders() as $k => $v) if (strcasecmp((string) $k, 'Authorization') === 0) $h = (string) $v;
        return preg_match('/^Bearer\s+(\S+)$/i', trim($h), $m) ? $m[1] : '';
    }

    /**
     * The member an access token speaks for (their lms_users row plus 'oauth_client'),
     * or null. A suspended account, a revoked or expired token: null.
     */
    public static function userFor(string $token): ?array
    {
        if ($token === '' || !str_starts_with($token, 'avat_')) return null;
        self::ensure();
        $st = Database::pdo()->prepare('SELECT t.id AS tid, t.client_id, t.scope, t.access_expires, t.revoked, c.client_name FROM oauth_tokens t LEFT JOIN oauth_clients c ON c.client_id = t.client_id WHERE t.access_hash = ?');
        $st->execute([self::hash($token)]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t || (int) $t['revoked'] === 1 || $t['access_expires'] < self::now() || !in_array(self::SCOPE, explode(' ', (string) $t['scope']), true)) return null;
        $st = Database::pdo()->prepare("SELECT u.* FROM lms_users u JOIN oauth_tokens t ON t.user_id = u.id WHERE t.id = ? AND u.status = 'active'");
        $st->execute([(int) $t['tid']]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) return null;
        Database::pdo()->prepare('UPDATE oauth_tokens SET last_used = ? WHERE id = ?')->execute([self::now(), (int) $t['tid']]);
        return $u + ['oauth_client' => (string) ($t['client_name'] ?? '')];
    }

    /** What a 401 says, so a client can find the sign-in (RFC 9728 §5.1). */
    public static function challenge(string $error = ''): string
    {
        return 'Bearer resource_metadata="' . self::apiBase() . '/.well-known/oauth-protected-resource"' . ($error !== '' ? ', error="' . $error . '"' : '');
    }

    /** A person's connected apps, and taking one away. */
    public static function connections(int $userId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT t.client_id, c.client_name, MAX(t.created_at) AS since, MAX(t.last_used) AS last_used FROM oauth_tokens t LEFT JOIN oauth_clients c ON c.client_id = t.client_id
                                        WHERE t.user_id = ? AND t.revoked = 0 AND t.refresh_expires > ? GROUP BY t.client_id, c.client_name ORDER BY since DESC');
        $st->execute([$userId, self::now()]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Who a registration limit counts: the address, or an IPv6 address's /64, which one machine can rotate through freely. */
    public static function rateKey(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) return 'v6_' . bin2hex(substr((string) inet_pton($ip), 0, 8));
        return $ip;
    }

    /** Every connection a person has, ended: their password changed or was reset (ADR 0149 amendment 2). */
    public static function revokeAllFor(int $userId): int
    {
        if ($userId <= 0) return 0;
        self::ensure();
        $st = Database::pdo()->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE user_id = ? AND revoked = 0');
        $st->execute([$userId]);
        return $st->rowCount();
    }

    public static function disconnect(int $userId, string $clientId): int
    {
        self::ensure();
        $st = Database::pdo()->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE user_id = ? AND client_id = ? AND revoked = 0');
        $st->execute([$userId, $clientId]);
        return $st->rowCount();
    }
}
