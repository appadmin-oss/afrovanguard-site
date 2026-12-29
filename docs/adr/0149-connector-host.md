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

