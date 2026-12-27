# 0138: The connector's sign-in accepts clients with a secret

- **Status:** Accepted (2026-12-27)

## Context

Adding the meeting-diary connector in Claude (ADR 0024) failed with "Couldn't register with Afrovanguard MCP's sign-in service". Claude's automatic registration (DCR) asks for a client with a secret (`client_secret_post`). Our registration accepted only public clients (`none`), so it refused Claude. Claude's other option, CIMD, is not supported here.

## Decision

- `McpOAuth::register` accepts `none`, `client_secret_post` and `client_secret_basic` (`McpOAuth::AUTH_METHODS`), and the server metadata lists all three.
  - A client registered with a secret gets one random secret (`avs_` plus 64 hex characters), shown once in the registration answer.
  - Only its SHA-256 hash is stored (`oauth_clients.secret_hash`), along with `auth_method` (migration 0073).
- The token endpoint checks the secret with `hash_equals` for such a client. It accepts the secret in the body or in an HTTP Basic header. A missing or wrong secret, or a Basic header naming another client, gets `invalid_client`.
- PKCE (S256) is still required for every client. Nothing else about sign-in changes.

## Consequences

- Claude's "Automatic registration (DCR)" works. Public clients work as before.
- A leaked database does not leak client secrets.
- "Auto-connect" (Anthropic signing members in with an identity token) is not supported yet. It would need the token endpoint to accept a signed identity assertion from Anthropic's issuer, and is a separate decision.
