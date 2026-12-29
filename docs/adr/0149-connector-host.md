# ADR 0149: the Claude connector gets its own host, mcp.afrovanguard.org.ng

- **Status:** accepted, 2026-12-29.

## Context

Adding the site to Claude as a custom connector failed with "HTTP 520". The shared host's ModSecurity drops every request whose User-Agent is `python-httpx` or `python-requests`, on every path. Claude's servers use `python-httpx`, and Cloudflare reports the dropped connection as 520. Turning ModSecurity off in cPanel made every request answer correctly. QServers will not change the server-wide rules; the ModSecurity switch in cPanel works per domain and subdomain.

## Decision

- The connector is served on its own subdomain, `mcp.afrovanguard.org.ng`, pointed at the same folder. ModSecurity is off for that subdomain only and stays on for the main site.
- On that host, discovery, registration, tokens and `/mcp` name that host (`McpOAuth::apiBase()`). The person still signs in on the main site (`authorization_endpoint`), because their browser is not blocked and their session lives there.
- That host serves only the connector paths (`McpOAuth::apiPathOk()`); everything else is a 404. `McpOAuth::refused()` runs in `lib/bootstrap.php` before anything else answers. The dev router and `.htaccess` do the same for files PHP never sees.
- A sign-in request may name either host's `/mcp` as its resource.
- On the main host nothing changes, so a connector already added at `https://afrovanguard.org.ng/mcp` keeps working whenever ModSecurity lets it through.

## Consequences

- Claude is added with `https://mcp.afrovanguard.org.ng/mcp`.
- The connector host has no ModSecurity. It still has the site's own guards: sign-in on every `/mcp` call, the rate limit, and the BotShield rules.
- Undoing this means asking the host to allow `python-httpx`, or moving hosts. Do not point the connector host at more of the site.
