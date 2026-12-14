# 0024 — Meeting notes become diary entries through a Claude connector; attendance feeds commitment, CPI and certificates

- **Status:** Accepted (2026-12). Batch P5 in `docs/enforcement.md`; `lib/MeetingDiary.php`, `lib/McpOAuth.php`, `lib/McpServer.php`; `tests/meetingdiary.test.php`.

## Context

Management meetings happen online. Their notes end up in a Claude chat, and copying them onto the site by hand was not happening. The aim: after a meeting, someone says "post this meeting's notes and attendance to Afrovanguard", and Claude does it. That attendance should then feed each member's meeting counts, the 50% commitment rule, the quarterly certificates and a CPI score.

## Decision

1. **A connector, not a copy-paste form.**
   - `/mcp` is a remote MCP server (Streamable HTTP, stateless, JSON responses). It offers three tools: `create_diary`, `record_attendance` and `find_member` (`lib/McpServer.php`).
   - The same actions are plain REST at `POST /api/diaries`, `POST /api/attendance` and `GET /api/members` (`integrations/meetings.php`).
   - Both call `lib/MeetingDiary.php`, so the rules live in one place.

2. **OAuth, not API keys.**
   - Claude's custom connectors sign each person in with OAuth. A key shared by the whole team cannot say who posted.
   - `lib/McpOAuth.php` is a small OAuth 2.1 server:
     - discovery (RFC 8414 and RFC 9728);
     - dynamic client registration (RFC 7591), public clients only;
     - the code flow with PKCE S256 only, with a consent screen at `/oauth/authorize.php`.
   - Tokens:
     - access tokens last 1 hour and refresh tokens 60 days;
     - only their SHA-256 hashes are stored;
     - a refresh token is replaced each time it is used;
     - a reused code or a replayed refresh token revokes the set.
   - People see and disconnect apps at `/oauth/connections.php`.
   - The existing integration tokens (`docs/integrations.md`) stay as they are, for apps acting as themselves.

3. **Who may post: admins and the secretariat.**
   - The site has no secretariat role, so it is a work role, `Secretariat`, set in Studio → Members.
   - An account admin, or an admin in `AdminRoles`, may also post.
   - Everyone else gets a refusal that names the role.

4. **The diary entry.**
   - A meeting becomes a private Diary entry by the poster, dated on the meeting day.
   - It has tabs for Decisions, Action items and Attendance.
   - It is shared with each matched attendee, so each sees it in their own diary.
   - A `meeting_diaries` row keeps who posted it, how (`mcp` or `api`) and from which app.

5. **Attendance.**
   - Members are matched by email first. If there is no email match, an exact name is used, but only when exactly one member has it.
   - Anyone not matched is returned with the reason, and is never guessed.
   - Only attendance where `on_time` is true counts, meaning they joined before the meeting started. A late arrival is kept on the record but not counted.
   - A poster cannot count their own attendance (HANDBOOK invariant 1). Their line is kept, and counts once another poster records it.
   - Expected attendees are the work role `Management meeting`, plus anyone recorded at that meeting.

6. **Commitment, CPI and certificates. A "session" is a calendar quarter.**
   - Commitment = (management meetings attended on time + Circle of Influence sessions attended + tasks kept by their agreed due date) ÷ (meetings expected + COI sessions marked + tasks due).
   - CPI = commitment % × 10, from 0 to 1000. 500 = 50% = pass.
   - Once a quarter has ended, the daily cron issues one certificate to each member at 50% or above. Each certificate has a serial `AVC-XXXXXXXXXX-YYYYQn`, which anyone can check at `/certificates/commitment.php`.
   - The Studio's Meeting diaries view lists the diaries and each quarter's figures.

7. **Apache drops `Authorization` before PHP sees it.** The root `.htaccess` passes it through, and routes `/.well-known/oauth-*`, `/api/*` and `/mcp`. `router.php` mirrors these routes for development.

## Consequences

- Posting needs no new screen. The Studio only reads.
- The figures depend on the `Management meeting` roster being kept up to date. Someone missing from it is expected only at meetings where they are recorded.
- A task with no completion time recorded counts as kept if it is done. Older tasks have none.
- Certificates are records with a public check page. A printable certificate image is not built yet.
- Separately, profiles (ADR 0023) treat an NGV intake flagged as a minor as current for 3 years. That limit is a judgement call.

## Alternatives considered

- **Per-user API keys:** a custom connector cannot hold one per person, and keys do not expire.
- **One meeting attendance table outside the Diary:** it would leave attendees without the notes.
- **Counting late arrivals as half:** the spec says attendance counts only if the member joined before the start.
