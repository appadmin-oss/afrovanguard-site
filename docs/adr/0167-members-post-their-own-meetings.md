# ADR 0167: members post their own meetings, and the connector returns to Claude

- **Status:** Accepted
- **Date:** 2026-12-31

## Context

Two things went wrong when connecting Claude through `https://mcp.afrovanguard.org.ng/mcp`:

1. **Pressing "Allow access" did nothing.** The browser refused the step back to Claude. The site's Content Security Policy (`form-action 'self' https://cacentre.afrovanguard.org.ng https://checkout.paystack.com`, set in `.htaccess`) also covers where a form's redirect lands. The consent form answered with a 302 to `claude.ai/api/mcp/auth_callback`, so the browser refused it.
2. **Posting needed an admin role or the Secretariat role.** The direction given: "It does not need admin access."

## Decision

**The way back to Claude.**
- After Allow or Cancel, `oauth/authorize.php` answers with a short page that moves on by itself (`meta refresh`) and has a Continue link.
- That is a plain navigation, which `form-action` does not cover, so `.htaccess` stays as it is.
- The address is still only one of `McpOAuth::REDIRECT_URIS` or loopback, checked before the page is drawn.

**Who may write.** `MeetingDiary::canWrite` is true for any active, email-verified member of the organisation (`LmsAuth::isOrgMember`). Such a member:
- posts a meeting diary, filed in their Diary;
- records attendance only on meetings they posted (`canWorkOn`);
- adds corrections and follow-ups only to meetings they posted;
- finds members by name only. They see no emails and cannot search by email, so a member cannot confirm someone's email.
- reads the meetings they posted or attended.

**Attendance a member records** is kept, but is not counted toward commitment (CPI, certificates) until an admin or the secretariat records it too. Commitment can't be raised by a friend's record.

**The secretariat and admins (`canPost`)** are unchanged: they read every meeting, work on any of them, and their attendance records count.

**Unverified accounts and public sign-ups** still read only what they attended and cannot post. The consent page tells them how to qualify. The tool descriptions in `McpServer` say the same.

## Consequences

- Any verified member can use the Claude connector for their own meetings.
- Attendance for commitment still needs a second person, the secretariat.
- If members' records should count without the secretariat, change `$staff` in `MeetingDiary::attend`. That is the decision this ADR protects.

## Amendment: every @afrovanguard.org.ng address (same day)

Direction: "Everyone should qualify with an @afrovanguard account."

`canWrite` is also true for anyone signed in with a confirmed `@afrovanguard.org.ng` address (`LmsAuth::isOrgEmail`, `AV_ORG_DOMAIN`), even if nobody has verified their membership. Two exceptions:
- an admin has **declined** them, which is still the one state that overrides everything;
- their account is suspended.

This applies only to posting meetings. It does not make the address a membership again; `MemberVerification` still decides that everywhere else.
