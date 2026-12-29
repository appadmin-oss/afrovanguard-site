# ADR 0149: the Claude connector gets its own host, mcp.afrovanguard.org.ng

- **Status:** accepted, 2026-12-29.

## Context

Adding the site to Claude as a custom connector failed with "HTTP 520". The shared host's ModSecurity drops every request whose User-Agent is `python-httpx` or `python-requests`, on every path. Claude's servers use `python-httpx`, and Cloudflare reports the dropped connection as 520. Turning ModSecurity off in cPanel made every request answer correctly. QServers will not change the server-wide rules; the ModSecurity switch in cPanel works per domain and subdomain.

## Decision

- The connector is served on its own subdomain, `mcp.afrovanguard.org.ng`. ModSecurity is off for that subdomain only and stays on for the main site.
- The subdomain's folder is `connector-host/`, not the site's root. It holds four files that each hand over to the real connector file (`mcp.php`, `oauth/token.php`, `oauth/register.php`, `oauth/metadata.php`), plus its own `.htaccess`, shipped as `htaccess-for-this-folder.txt`. Nothing else of the site exists on that host. Pointing the subdomain at the site's root would have exposed every PHP file that does not load `lib/bootstrap.php`, such as the blog, to requests without ModSecurity.
- On that host, discovery, registration, tokens and `/mcp` name that host (`McpOAuth::apiBase()`). The person still signs in on the main site (`authorization_endpoint`), because their browser is not blocked and their session lives there.
- That host serves only the connector paths (`McpOAuth::apiPathOk()`); everything else is a 404. As a second layer behind the folder, `McpOAuth::refused()` runs in `lib/bootstrap.php` before anything else answers. The dev router and `.htaccess` do the same for files PHP never sees.
- A sign-in request may name either host's `/mcp` as its resource.
- On the main host nothing changes, so a connector already added at `https://afrovanguard.org.ng/mcp` keeps working whenever ModSecurity lets it through.

## Consequences

- Claude is added with `https://mcp.afrovanguard.org.ng/mcp`.
- The connector host has no ModSecurity. It still has the site's own guards: sign-in on every `/mcp` call, the rate limit, and the BotShield rules.
- Undoing this means asking the host to allow `python-httpx`, or moving hosts. Do not point the connector host at more of the site.

## Amendment 1 (2026-12-29): the audit before going live

Everything the connector host can reach was read again: the four connector files, `McpOAuth`, the tools in `McpServer` and the meeting code they call. Fixed:

- **Codes only go back to Claude.** A sign-in code may only be sent to `claude.ai`, `claude.com` or this machine (`localhost`, for Claude Code and Claude Desktop), over https except on this machine, with no `user@` in the address (`McpOAuth::REDIRECT_HOSTS`). Before this, anyone could register an app named "Claude" that sent codes to their own site, then trick a member into approving it. Apps registered before the rule are checked again when someone signs in.
- **A code or refresh key gives keys once, even under a race.** Each is claimed with a compare-and-set (`... WHERE id = ? AND used = 0`, `... AND revoked = 0`); a request that loses the race gets `invalid_grant`.
- **Registration cannot pile up.** Besides 20 an hour from one address, there are at most 300 a day across the site, and registrations nobody signed in with are cleared after a day.
- **The connector host's `.htaccess` hands the Authorization header to PHP** the way the main site does, so tokens are read on any PHP setup.

Checked and left as they were: every tool checks the member's permission (`canPost` to write, `canRead`/`visibleWhere` to read); consent is CSRF-checked, same-origin, rate-limited and cannot be framed; addresses come from `CF-Connecting-IP` only when the request came from Cloudflare; codes last five minutes and are stored hashed, as are tokens.


## Amendment 2: the independent review (2026-12-29)

A second reviewer, briefed on the files but not on our conclusions, tested the connector on a local copy. Fixed:

- **Attendance matches only verified members.** `MeetingDiary::match` used to accept any active account, including a public sign-up that had chosen a board member's name or an account whose email was never confirmed. That account then read the meeting, got attendance credit and was given tasks. Now a match must be email-verified and `LmsAuth::isOrgMember` (staff verified them, or their role is member or above). Other accounts are skipped, so an impostor cannot make a real member's name look shared either.
- **Size and batch limits.** This host runs without ModSecurity, so nothing capped the body. `/mcp` now refuses bodies over 256 KB (413) before reading, refuses batches of more than 10 messages, and counts every message in a batch toward the person's limit. Registration and the token endpoint read at most 16 KB. The folder's `.htaccess` adds `LimitRequestBody 262144`.
- **Exact return addresses.** Codes go only to `https://claude.ai/api/mcp/auth_callback` and `https://claude.com/api/mcp/auth_callback`, not any path on those hosts. Loopback stays for Claude Code and Claude Desktop.
- **Connections end.** A password change, a password reset and the claim of an unverified account revoke every app connection (`McpOAuth::revokeAllFor`). A connection lasts at most 180 days from when the person allowed it, however often it is refreshed (`oauth_tokens.family_at`, migration 0079).
- **A replayed code needs the verifier.** The return address and PKCE are checked before a reused code revokes anything, so someone who only saw a code cannot disconnect the member.
- **Registration limits.** IPv6 addresses count by their /64. Registration and the token endpoint send no CORS headers, so web pages cannot register apps from their visitors' browsers. The log records the visitor's address, not Cloudflare's.
- **Deployment.** The folder's `.htaccess` lets `/.well-known/acme-challenge/`, `pki-validation/` and `cpanel-dcv/` through so AutoSSL can renew, and unsets `X-Powered-By`. The `mcp` DNS record must be proxied (orange cloud), or the server's address is published.

Left as it is, on purpose: a secretariat poster can still edit another poster's diary and record attendance for past meetings. That is how the secretariat works today; narrowing it is a separate decision.

The compare-and-set claims are checked by reading the code: a sequential test cannot make two requests race. HawkScan was not run (HAWK_API_KEY unset).
