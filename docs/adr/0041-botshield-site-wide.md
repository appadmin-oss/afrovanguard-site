# ADR 0041: Automated scripts are kept off the whole site

- **Status:** Accepted
- **Date:** 2026-12

## Context

The contact form kept receiving bot messages ("New note from @handle: share.google link") in every field. FormGuard scored each form on its own, but scripts could POST to any PHP endpoint with no browser at all, and scanners probed for `.env`, `.git/` and `phpinfo.php`.

## Decision

- **Two layers.** `.htaccess` refuses known scanners, probe paths, and writes (POST, PUT, PATCH, DELETE) from an empty, script or headless User-Agent, before PHP starts. `lib/BotShield.php`, called last in `lib/bootstrap.php`, applies the same rules to every PHP request and adds what Apache cannot see.
- **What BotShield refuses.**
  - Scanners (sqlmap, nikto, nuclei and others), on any method.
  - Writes with no User-Agent or a script one (curl, wget, python, Go, axios, Postman, headless Chrome and others).
  - Writes from an IP on the Form protection block list.
  - More than 40 writes in 10 minutes from one IP, outside Studio and the portal, from a caller with neither browser proof nor a learner session. Many people share one carrier address (CGNAT), so the cap never counts a proven browser or a signed-in learner.
- **What it never touches.** Reading (GET, HEAD, OPTIONS). Machine callers: a request with an `Authorization` header, a signature header (NGG, Paystack, GitHub, HMAC and the like), or a path in `BotShield::EXEMPT` (webhooks, integrations, workers, OAuth, MCP, API, payment callbacks, health).
- **Browser proof.** Every page fetches `/shield.php`, which sets `av_pass`: an HttpOnly cookie, signed with `av_mac('bot-pass')`, good for 14 days. A form sent without it scores +3 in FormGuard, and with no page timer +2. That holds a form for a person to release in Form protection; it never drops it.
- **Contact spam.** A link, bare domain or chat handle in a one-line field (name, location, subject, a testimony's line) is blocked silently. `share.google` and `g.co` count as shorteners.
- **Refusals** answer 403 (JSON for PHP endpoints) and are logged once per IP per 10 minutes in Form protection.

## Consequences

- A partner that posts to this site from a script must send its signature or `Authorization` header, or use an exempt path. Tests that drive the site over HTTP send a browser User-Agent.
- This covers afrovanguard.org.ng only. CACENTRE, NextGen Genius and other subdomains need their own copy, or a zone-wide rule at the CDN (Cloudflare Bot Fight Mode or WAF).
- Undoing this means removing the `BotShield::guard()` call and the `.htaccess` block. The FormGuard scoring stands on its own.
